<?php

declare(strict_types = 1);

// {{{ License
// This file is part of GNU social - https://www.gnu.org/software/social
//
// GNU social is free software: you can redistribute it and/or modify
// it under the terms of the GNU Affero General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// GNU social is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU Affero General Public License for more details.
//
// You should have received a copy of the GNU Affero General Public License
// along with GNU social.  If not, see <http://www.gnu.org/licenses/>.
// }}}

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\DB;
use App\Core\Event;
use App\Core\HTTPClient;
use App\Core\Queue;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubQuote;
use Plugin\ActivityPub\Entity\ActivitypubQuoteAuthorization;
use Plugin\ActivityPub\Entity\ActivitypubRelay;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\InstanceActor;
use Plugin\ActivityPub\Util\Model;
use Plugin\DeleteNote\DeleteNote;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class RelayTest extends GNUsocialTestCase
{
    private const PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';

    private object $bus;
    private mixed $old_client;

    /**
     * @var array<string, array|int|string> what other servers answer with
     */
    private array $remote = [];

    /**
     * @var array<array{string, string, array, ?string}>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bus = new class implements MessageBusInterface {
            public array $messages = [];
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;
                return new Envelope($message);
            }
        };
        $this->old_client = (new ReflectionProperty(HTTPClient::class, 'client'))->getValue();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(HTTPClient::class, 'client'))->setValue(null, $this->old_client);
        parent::tearDown();
    }

    private function mock(): void
    {
        Queue::setMessageBus($this->bus);
        (new ReflectionProperty(HTTPClient::class, 'client'))->setValue(null, new MockHttpClient(function (string $method, string $url, array $options) {
            $this->sent[] = [$method, $url, $options['headers'], $options['body'] ?? null];
            $answer       = $this->remote[$url] ?? ($method === 'POST' ? 202 : 404);
            return \is_int($answer) ? new MockResponse('', ['http_code' => $answer]) : new MockResponse(\is_string($answer) ? $answer : json_encode($answer), ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']]);
        }));
    }

    private function queued(string $queue): array
    {
        $messages            = array_values(array_filter($this->bus->messages, fn ($m) => $m->queue === $queue));
        $this->bus->messages = [];
        return $messages;
    }

    private static function process(object $message): void
    {
        $retry = [];
        Event::handle('Queue' . ucfirst(str_replace('_', '', $message->queue)), [...$message->payload, &$retry]);
    }

    private function actor(string $uri, string $type = 'Person'): ActivitypubActor
    {
        $key                = openssl_pkey_new(['private_key_bits' => 2048]);
        $this->remote[$uri] = [
            '@context'          => ['https://www.w3.org/ns/activitystreams', 'https://w3id.org/security/v1'],
            'id'                => $uri,
            'type'              => $type,
            'preferredUsername' => basename($uri),
            'inbox'             => \dirname($uri, 2) . '/inbox',
            'publicKey'         => ['id' => "{$uri}#main-key", 'owner' => $uri, 'publicKeyPem' => openssl_pkey_get_details($key)['key']],
        ];
        return DB::findOneBy(ActivitypubActor::class, ['actor_id' => Explorer::getOneFromUri($uri)->getId()]);
    }

    private function note(string $uri, string $author, array $extra = []): array
    {
        return $this->remote[$uri] = [
            '@context'     => 'https://www.w3.org/ns/activitystreams',
            'id'           => $uri,
            'type'         => 'Note',
            'attributedTo' => $author,
            'content'      => '<p>' . basename($uri) . '</p>',
            'published'    => '2026-12-12T00:00:00Z',
            'to'           => [self::PUBLIC],
            'cc'           => [],
            ...$extra,
        ];
    }

    private static function receive(ActivitypubActor $sender, array $activity): void
    {
        $retry = [];
        Event::handle('QueueActivitypubInbox', [$sender, $sender->getActor(), Model::jsonToType(json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', ...$activity])), &$retry]);
    }

    private static function find(string $uri): null|Actor|Note
    {
        return ActivityPub::findKnown($uri);
    }

    public function testRelay()
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->mock();

        // Only for operators
        $client->loginUser(DB::findOneBy('local_user', ['nickname' => 'some_user']));
        $client->request('GET', '/admin/relays');
        static::assertResponseStatusCodeSame(403);
        $operator = DB::findOneBy('local_user', ['nickname' => 'admin'], return_null: true) ?? DB::findOneBy('local_user', ['nickname' => 'localadmin']);
        $client->loginUser($operator);
        $client->request('GET', '/admin/relays');
        static::assertResponseIsSuccessful();
        $client->submitForm('Add and enable', ['add_relay[inbox_url]' => 'https://relay.test/inbox']);
        $relay = DB::findOneBy(ActivitypubRelay::class, ['inbox_url' => 'https://relay.test/inbox']);
        static::assertSame(ActivitypubRelay::PENDING, $relay->getState());
        Queue::setMessageBus($this->bus);
        $this->queued('');

        $relay->enable();
        DB::persist($relay);
        DB::flush();
        $this->sent = [];
        self::process($this->queued('ActivitypubAccept')[0]);
        $follow = json_decode($this->sent[0][3], true);
        static::assertSame('https://relay.test/inbox', $this->sent[0][1]);
        static::assertSame(['Follow', InstanceActor::get()->getUri(), self::PUBLIC], [$follow['type'], $follow['actor'], $follow['object']]);

        // It isn't used until it accepts
        $author = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        Posting::storeLocalNote($author, 'too early', 'text/plain', locale: 'en');
        static::assertSame([], $this->queued('ActivitypubRelay'));
        $relay_actor = $this->actor('https://relay.test/actor/relay', 'Application');
        $this->note('https://someone.test/notes/1', 'https://someone.test/users/alice');
        self::receive($relay_actor, ['id' => 'https://relay.test/accept', 'type' => 'Accept', 'actor' => $relay_actor->getUri(), 'object' => ['type' => 'Follow', 'id' => $follow['id'], 'actor' => $follow['actor'], 'object' => $follow['object']]]);
        $relay = DB::findOneBy(ActivitypubRelay::class, ['inbox_url' => 'https://relay.test/inbox']);
        static::assertTrue($relay->isEnabled());

        // Public notes are sent, with a signature that anyone can verify
        [, $restricted] = Posting::storeLocalNote($author, 'restricted', 'text/plain', locale: 'en', scope: VisibilityScope::LOCAL);
        static::assertSame([], $this->queued('ActivitypubRelay'));
        [, $note]   = Posting::storeLocalNote($author, "relayed \"note\"\n#tag", 'text/plain', locale: 'en');
        $deliveries = $this->queued('ActivitypubRelay');
        static::assertCount(1, $deliveries);
        $this->sent = [];
        self::process($deliveries[0]);
        static::assertSame('https://relay.test/inbox', $this->sent[0][1]);
        $create = json_decode($this->sent[0][3], true);
        static::assertSame(['Create', $note->getUrl(), 'RsaSignature2017'], [$create['type'], $create['object']['id'], $create['signature']['type']]);
        static::assertSame([self::PUBLIC], $create['object']['interactionPolicy']['canQuote']['automaticApproval']);
        file_put_contents(sys_get_temp_dir() . '/ld-signature.json', json_encode(['document' => $create, 'key' => \Plugin\ActivityPub\Entity\ActivitypubRsa::getByActor($author)->getPublicKey()]));

        DeleteNote::deleteNote($note, $author);
        DB::flush();
        $deliveries = $this->queued('ActivitypubRelay');
        static::assertCount(1, $deliveries);
        $this->sent = [];
        self::process($deliveries[0]);
        static::assertSame('Delete', json_decode($this->sent[0][3], true)['type']);
        DeleteNote::deleteNote($restricted, $author);
        DB::flush();
        static::assertSame([], $this->queued('ActivitypubRelay'));

        // What it sends, in either of the ways relays do it. The content is always the one of the origin
        $alice = $this->actor('https://someone.test/users/alice');
        self::receive($relay_actor, ['id' => 'https://relay.test/2', 'type' => 'Announce', 'actor' => $relay_actor->getUri(), 'object' => 'https://someone.test/notes/1']);
        static::assertSame('<p>1</p>', self::find('https://someone.test/notes/1')->getRendered());
        $second = $this->note('https://someone.test/notes/2', 'https://someone.test/users/alice');
        self::receive($relay_actor, ['id' => 'https://someone.test/notes/2/activity', 'type' => 'Create', 'actor' => $alice->getUri(), 'object' => [...$second, 'content' => 'changed']]);
        static::assertSame('<p>2</p>', self::find('https://someone.test/notes/2')->getRendered());
        $this->note('https://someone.test/notes/private', 'https://someone.test/users/alice', ['to' => ['https://someone.test/users/alice/followers']]);
        self::receive($relay_actor, ['id' => 'https://relay.test/3', 'type' => 'Announce', 'actor' => $relay_actor->getUri(), 'object' => 'https://someone.test/notes/private']);
        static::assertNull(self::find('https://someone.test/notes/private'));

        // Not from someone who isn't a relay
        $mallory = $this->actor('https://mallory.test/users/mallory');
        $this->note('https://someone.test/notes/3', 'https://someone.test/users/alice');
        self::receive($mallory, ['id' => 'https://someone.test/notes/3/activity', 'type' => 'Create', 'actor' => $alice->getUri(), 'object' => 'https://someone.test/notes/3']);
        static::assertNull(self::find('https://someone.test/notes/3'));
        $delete = ['id' => 'https://someone.test/notes/2/delete', 'type' => 'Delete', 'actor' => $alice->getUri(), 'object' => 'https://someone.test/notes/2'];
        self::receive($relay_actor, $delete);
        static::assertNotNull(self::find('https://someone.test/notes/2')); // It's still there
        $this->remote['https://someone.test/notes/2'] = 410;
        self::receive($relay_actor, $delete);
        static::assertNull(self::find('https://someone.test/notes/2'));

        // Edited
        self::receive($alice, ['id' => 'https://someone.test/notes/1/update', 'type' => 'Update', 'actor' => $alice->getUri(), 'object' => [...$this->remote['https://someone.test/notes/1'], 'content' => '<p>edited</p>', 'summary' => str_repeat('a', 300)]]);
        $edited = self::find('https://someone.test/notes/1');
        static::assertSame(['<p>edited</p>', 129], [$edited->getRendered(), mb_strlen($edited->getTitle())]);

        $relay = DB::findOneBy(ActivitypubRelay::class, ['inbox_url' => 'https://relay.test/inbox']);
        $relay->disable();
        DB::persist($relay);
        DB::flush();
        $this->sent = [];
        self::process($this->queued('ActivitypubAccept')[0]);
        $undo = json_decode($this->sent[0][3], true);
        static::assertSame(['Undo', $follow['id']], [$undo['type'], $undo['object']['id']]);
        Posting::storeLocalNote($author, 'too late', 'text/plain', locale: 'en');
        static::assertSame([], $this->queued('ActivitypubRelay'));
    }

    public function testQuotes()
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->mock();
        $alice   = $this->actor('https://quotes.test/users/alice');
        $bob     = $this->actor('https://other.test/users/bob');
        $base    = 'https://quotes.test/notes/';
        $quoted  = 'https://other.test/notes/quoted';
        $shown   = fn (string $uri): bool => !\is_null(ActivitypubQuote::getByNoteId(self::find($uri)->getId())?->getQuoted());
        $receive = function (string $id, array $properties) use ($alice, $base): Note {
            $note = $this->note($base . $id, $alice->getUri(), $properties);
            self::receive($alice, ['id' => "{$base}{$id}/activity", 'type' => 'Create', 'actor' => $alice->getUri(), 'object' => $note, 'to' => $note['to']]);
            foreach ($this->queued('ActivitypubQuote') as $message) {
                self::process($message);
            }
            return DB::findOneBy(Note::class, ['id' => self::find($base . $id)->getId()]);
        };

        // As Misskey and others say it, which is up to the author if they don't say otherwise
        $this->remote['https://other.test/image.gif'] = base64_decode('R0lGODlhAQABAIAAAP///wAAACwAAAAAAQABAAACAkQBADs=');
        $this->note($quoted, $bob->getUri(), ['attachment' => [['type' => 'Image', 'url' => 'https://other.test/image.gif', 'mediaType' => 'image/gif']]]);
        $note = $receive('misskey', ['_misskey_quote' => $quoted, 'quoteUrl' => $quoted, 'content' => "<p>look<span class=\"quote-inline\"><br><br>RE: <a href=\"{$quoted}\">{$quoted}</a></span></p>"]);
        static::assertTrue($shown($base . 'misskey'));
        static::assertSame('<p>look</p>', $note->getRendered());
        $client->request('GET', "/object/note/{$note->getUuid()}");
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('.note-quote', 'quoted');
        static::assertSelectorTextContains('.note-quote-attachments', 'An attachment');
        static::assertSelectorNotExists('.note-links');

        // As Mastodon does, with the author's permission
        $policy        = ['interactionPolicy' => ['canQuote' => ['automaticApproval' => [$bob->getUri()]]]];
        $authorization = 'https://other.test/authorizations/1';
        $this->note($quoted, $bob->getUri(), $policy);
        $receive('denied', ['quote' => $quoted]);
        static::assertFalse($shown($base . 'denied'));
        $receive('fake', ['quote' => $quoted, 'quoteAuthorization' => 'https://quotes.test/authorizations/1']);
        static::assertFalse($shown($base . 'fake'));
        $this->remote[$authorization] = ['id' => $authorization, 'type' => 'QuoteAuthorization', 'attributedTo' => $bob->getUri(), 'interactingObject' => "{$base}allowed", 'interactionTarget' => $quoted];
        $receive('allowed', ['quote' => $quoted, 'quoteAuthorization' => $authorization]);
        static::assertTrue($shown($base . 'allowed'));
        $receive('reused', ['quote' => $quoted, 'quoteAuthorization' => $authorization]);
        static::assertFalse($shown($base . 'reused'));
        self::receive($bob, ['id' => "{$authorization}/delete", 'type' => 'Delete', 'actor' => $bob->getUri(), 'object' => $authorization]);
        static::assertFalse($shown($base . 'allowed'));

        // Asking to quote one of ours
        $author   = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        [, $ours] = Posting::storeLocalNote($author, 'quote me', 'text/plain', locale: 'en');
        $quoting  = $this->note($base . 'ours', $alice->getUri(), ['quote' => $ours->getUrl()]);
        $this->queued('');
        self::receive($alice, ['id' => 'https://quotes.test/requests/1', 'type' => 'QuoteRequest', 'actor' => $alice->getUri(), 'object' => $ours->getUrl(), 'instrument' => $quoting]);
        $accept = json_decode(array_values(array_filter($this->bus->messages, fn ($m) => $m->queue === 'ActivitypubAccept'))[0]->payload[1], true);
        foreach ($this->queued('ActivitypubQuote') as $message) {
            self::process($message);
        }
        static::assertSame(['Accept', $author->getUri(), 'https://quotes.test/requests/1'], [$accept['type'], $accept['actor'], $accept['object']['id']]);
        static::assertTrue($shown($base . 'ours'));
        static::assertSame(1, DB::count('notification', ['target_id' => $author->getId(), 'activity_id' => DB::findOneBy('activity', ['object_type' => 'note', 'object_id' => self::find($base . 'ours')->getId()])->getId()]));
        $client->request('GET', parse_url($accept['result'], \PHP_URL_PATH));
        static::assertResponseIsSuccessful();
        $stamp = json_decode($client->getResponse()->getContent(), true);
        static::assertSame([$accept['result'], 'QuoteAuthorization', $author->getUri(), $base . 'ours', $ours->getUrl()], [$stamp['id'], $stamp['type'], $stamp['attributedTo'], $stamp['interactingObject'], $stamp['interactionTarget']]);

        // Unless it isn't public
        [, $restricted] = Posting::storeLocalNote($author, 'restricted', 'text/plain', locale: 'en', scope: VisibilityScope::MESSAGE);
        $this->queued('');
        self::receive($alice, ['id' => 'https://quotes.test/requests/2', 'type' => 'QuoteRequest', 'actor' => $alice->getUri(), 'object' => $restricted->getUrl(), 'instrument' => $base . 'restricted']);
        static::assertSame([], $this->queued('ActivitypubAccept'));
        static::assertSame(1, DB::count(ActivitypubQuoteAuthorization::class, []));
    }

    public function testOtherTypes()
    {
        static::bootKernel();
        $this->mock();
        $alice  = $this->actor('https://types.test/users/alice');
        $create = function (string $id, array $properties) use ($alice): Note {
            $note = $this->note("https://types.test/{$id}", $alice->getUri(), $properties);
            unset($note['cc']);
            self::receive($alice, ['id' => "https://types.test/{$id}/activity", 'type' => 'Create', 'actor' => $alice->getUri(), 'object' => $note]);
            return self::find("https://types.test/{$id}");
        };
        $poll = $create('poll', ['type' => 'Question', 'oneOf' => [['type' => 'Note', 'name' => 'yes'], ['type' => 'Note', 'name' => '<no>']]]);
        static::assertStringContainsString('<li>yes</li><li>&lt;no&gt;</li>', $poll->getRendered());
        $video = $create('video', [
            'type'         => 'Video',
            'name'         => 'A video',
            'attributedTo' => [['type' => 'Person', 'id' => $alice->getUri()], ['type' => 'Group', 'id' => 'https://types.test/channels/1']],
            'url'          => [['type' => 'Link', 'mediaType' => 'video/mp4', 'href' => 'https://types.test/1.mp4'], ['type' => 'Link', 'mediaType' => 'text/html', 'href' => 'https://types.test/watch/1']],
        ]);
        static::assertSame(['A video', 'https://types.test/watch/1'], [$video->getTitle(), $video->getUrl()]);
        static::assertStringContainsString('href="https://types.test/watch/1"', $video->getRendered());
        // With something attached, in a conversation that we didn't have
        $this->remote['https://types.test/image.gif'] = base64_decode('R0lGODlhAQABAIAAAP///wAAACwAAAAAAQABAAACAkQBADs=');
        $this->note('https://types.test/root', $alice->getUri());
        $this->note('https://types.test/reply', $alice->getUri(), ['inReplyTo' => 'https://types.test/root', 'attachment' => [['type' => 'Image', 'url' => 'https://types.test/image.gif', 'mediaType' => 'image/gif']]]);
        $last = $create('last', ['inReplyTo' => 'https://types.test/reply']);
        static::assertSame(self::find('https://types.test/root')->getConversationId(), $last->getConversationId());
        static::assertCount(1, self::find('https://types.test/reply')->getAttachments());

        $create('unknown', ['type' => 'Note', 'content' => null, 'contentMap' => ['ko' => '<p>안녕</p>'], 'tag' => ['type' => 'Emoji', 'name' => ':a:'], 'attachment' => ['type' => 'PropertyValue']]);
        $korean = self::find('https://types.test/unknown');
        static::assertSame(['<p>안녕</p>', 'ko'], [$korean->getRendered(), $korean->getLanguageLocale()]);
    }

    public function testSearch()
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->mock();
        $uri                                                                                         = 'https://find4.test/users/carol';
        $this->remote[$uri]                                                                          = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $uri, 'type' => 'Person', 'preferredUsername' => 'carol', 'inbox' => 'https://find4.test/inbox', 'publicKey' => ['id' => "{$uri}#main-key", 'owner' => $uri, 'publicKeyPem' => openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key']]];
        $links                                                                                       = ['subject' => 'acct:carol@find4.test', 'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => $uri]]];
        $this->remote['https://find4.test/.well-known/webfinger?resource=acct%3Acarol%40find4.test'] = $links;
        $this->note('https://find4.test/notes/1', $uri);

        // Not for anyone
        $client->request('GET', '/search?q=' . urlencode('@carol@find4.test'));
        static::assertResponseIsSuccessful();
        static::assertNull(self::find($uri));
        static::assertSame([], $this->sent);

        $client->loginUser(DB::findOneBy('local_user', ['nickname' => 'some_user']));
        $client->request('GET', '/search?q=' . urlencode('@carol@find4.test'));
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('.search-results', 'carol');
        static::assertInstanceOf(Actor::class, self::find($uri));
        $client->request('GET', '/search?q=' . urlencode('https://find4.test/notes/1'));
        static::assertInstanceOf(Note::class, self::find('https://find4.test/notes/1'));
        static::assertSelectorExists('.search-results article');

        $client->request('GET', '/search?q=' . urlencode('@some_user@' . Common::config('site', 'server')));
        static::assertSelectorTextContains('.search-results', 'some_user');
        $client->request('GET', '/search?q=' . urlencode('@nobody@find4.test'));
        static::assertResponseIsSuccessful();
    }

    public function testInstanceActorAndNodeInfo()
    {
        $client = static::createClient();
        $uri    = InstanceActor::get()->getUri();
        $server = Common::config('site', 'server');
        $client->request('GET', '/.well-known/webfinger.json?resource=' . urlencode('acct:' . InstanceActor::NICKNAME . "@{$server}"));
        static::assertResponseIsSuccessful();
        static::assertContains($uri, array_column(json_decode($client->getResponse()->getContent(), true)['links'], 'href'));
        $client->request('GET', parse_url($uri, \PHP_URL_PATH), server: ['HTTP_ACCEPT' => 'application/activity+json']);
        static::assertResponseIsSuccessful();
        static::assertSame('Application', json_decode($client->getResponse()->getContent(), true)['type']);

        $client->request('GET', '/.well-known/nodeinfo');
        $client->request('GET', parse_url(json_decode($client->getResponse()->getContent(), true)['links'][0]['href'], \PHP_URL_PATH));
        static::assertResponseIsSuccessful();
        static::assertSame('gnusocial', json_decode($client->getResponse()->getContent(), true)['software']['name']);
    }
}
