<?php

declare(strict_types = 1);

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use App\Core\HTTPClient;
use App\Core\Queue;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Formatting;
use App\Util\GNUsocialTestCase;
use Component\FreeNetwork\FreeNetwork;
use Component\Notification\Entity\Notification;
use Component\Posting\Posting;
use Component\Subscription\Entity\ActorSubscription;
use Exception;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Plugin\ActivityPub\Util\Model;
use Plugin\DeleteNote\DeleteNote;
use Plugin\Favourite\Entity\NoteFavourite;
use Plugin\RepeatNote\Entity\NoteRepeat;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class FollowTest extends GNUsocialTestCase
{
    private const FOLLOWER = 'https://instance.gnusocial.test/actor/42'; // From the fixtures

    private static function post(KernelBrowser $client, string $path, array $activity, string $key): int
    {
        $body    = json_encode($activity, \JSON_UNESCAPED_SLASHES);
        $server  = Common::config('site', 'server') ?: 'localhost';
        $headers = [
            '(request-target)' => "post {$path}",
            'host'             => $server,
            'date'             => gmdate('D, d M Y H:i:s \G\M\T'),
            'digest'           => 'SHA-256=' . base64_encode(hash('sha256', $body, true)),
            'content-type'     => 'application/activity+json',
        ];
        openssl_sign(implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($headers), $headers)), $signature, $key, \OPENSSL_ALGO_SHA256);
        $client->request('POST', $path, server: [
            'HTTP_HOST'      => $server,
            'HTTP_DATE'      => $headers['date'],
            'HTTP_DIGEST'    => $headers['digest'],
            'CONTENT_TYPE'   => $headers['content-type'],
            'HTTP_SIGNATURE' => 'keyId="' . self::FOLLOWER . '#main-key",algorithm="rsa-sha256",headers="' . implode(' ', array_keys($headers)) . '",signature="' . base64_encode($signature) . '"',
        ], content: $body);
        return $client->getResponse()->getStatusCode();
    }

    private static function recordingBus(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            public array $messages = [];
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;
                return new Envelope($message);
            }
        };
    }

    public function testNoteDelivery()
    {
        static::bootKernel();
        // This is done by the queue worker, so without any request
        (new ReflectionProperty(FreeNetwork::class, 'protocols'))->setValue(null, []);
        $command = new ConsoleCommandEvent(null, new ArrayInput([]), new NullOutput());
        $GLOBALS['GNUSOCIAL']->onCommand($command);
        $bus      = self::recordingBus();
        $ap_actor = DB::findOneBy(ActivitypubActor::class, ['uri' => self::FOLLOWER]);
        $followed = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $ids      = ['subscriber_id' => $ap_actor->getActorId(), 'subscribed_id' => $followed->getId()];
        DB::persist($subscription = ActorSubscription::create($ids));
        DB::flush();
        Cache::delete(Actor::cacheKeys($followed->getId())['subscribers']);
        Queue::setMessageBus($bus);
        $property = new ReflectionProperty(HTTPClient::class, 'client');
        $old      = $property->getValue();

        // Notes are sent to who follows their author, and again if that failed
        $bus->messages = [];
        [, $note]      = Posting::storeLocalNote($followed, 'federated #hashtag', 'text/plain', locale: 'en');
        $remote        = array_values(array_filter($bus->messages, fn ($m) => $m->queue === 'NotificationRemote'));
        static::assertCount(1, $remote);
        $bus->messages = [];
        $retry         = [];
        Event::handle('QueueNotificationRemote', [...$remote[0]->payload, &$retry]);
        $deliveries = array_values(array_filter($bus->messages, fn ($m) => $m->queue === 'ActivitypubPostman'));
        static::assertCount(1, $deliveries);
        $sent    = [];
        $answers = [401, 401, 503, 202, 410];
        $property->setValue(null, new MockHttpClient(function (string $method, string $url, array $options) use (&$sent, &$answers) {
            $sent[] = [$url, json_decode($options['body'], true), implode("\n", $options['headers'])];
            return new MockResponse('{"error":"x"}', ['http_code' => array_shift($answers)]);
        }));
        try {
            foreach ([true, true, false, false] as $fails) {
                $thrown = false;
                try {
                    Event::handle('QueueActivitypubPostman', [...$deliveries[0]->payload, &$retry]);
                } catch (Exception) {
                    $thrown = true;
                }
                static::assertSame($fails, $thrown);
            }
        } finally {
            $property->setValue(null, $old);
        }
        static::assertCount(5, $sent);
        // When it's refused, it's signed in the other way
        static::assertStringNotContainsString('Signature-Input:', $sent[0][2]);
        static::assertStringContainsString('Signature-Input: sig1=("@method" "@target-uri" "content-digest")', $sent[1][2]);
        // Both to who passes it on and who gets it from them
        static::assertSame('RsaSignature2017', $sent[0][1]['signature']['type']);
        static::assertSame($ap_actor->getInboxSharedUri(), $sent[0][0]);
        static::assertSame(['Create', $followed->getUri(), 'Note'], [$sent[0][1]['type'], $sent[0][1]['actor'], $sent[0][1]['object']['type']]);
        static::assertMatchesRegularExpression('%href="https?://[^/"]+/note-tag/hashtag%', $sent[0][1]['object']['content']);

        // And so is that it was deleted
        $bus->messages = [];
        DeleteNote::deleteNote($note, $followed);
        DB::flush();
        $remote = array_values(array_filter($bus->messages, fn ($m) => $m->queue === 'NotificationRemote'));
        static::assertCount(1, $remote);
        $delete = Model::toType($remote[0]->payload[1]);
        static::assertSame(['Delete', 'Tombstone', $note->getUrl()], [$delete->get('type'), $delete->get('object')->get('type'), $delete->get('object')->get('id')]);

        // Unless they never had it
        [, $note]      = Posting::storeLocalNote($followed, 'local', 'text/plain', locale: 'en', scope: VisibilityScope::LOCAL);
        $bus->messages = [];
        DeleteNote::deleteNote($note, $followed);
        static::assertSame([], array_filter($bus->messages, fn ($m) => $m->queue === 'NotificationRemote'));

        DB::remove($subscription);
        DB::flush();
        Cache::delete(Actor::cacheKeys($followed->getId())['subscribers']);
    }

    public function testInteractionsWithRemoteNotes()
    {
        $client   = static::createClient();
        $client->disableReboot();
        $ap_actor = DB::findOneBy(ActivitypubActor::class, ['uri' => self::FOLLOWER]);
        $user     = DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']);
        // Its author is also subscribed to who repeats it
        $ids = ['subscriber_id' => $ap_actor->getActorId(), 'subscribed_id' => $user->getId()];
        DB::persist($subscription = ActorSubscription::create($ids));
        DB::flush();
        Cache::delete(Actor::cacheKeys($user->getId())['subscribers']);
        $note = Model\Note::fromJson(Model::jsonToType(json_encode([
            '@context'     => 'https://www.w3.org/ns/activitystreams',
            'id'           => 'https://instance.gnusocial.test/object/note/relayed',
            'type'         => 'Note',
            'attributedTo' => self::FOLLOWER,
            'content'      => '<p>relayed #<span>tag</span></p>',
            'contentMap'   => ['ko' => ['<p>relayed #<span>tag</span></p>']],
            'tag'          => [['type' => 'Hashtag', 'name' => '#tag', 'href' => 'https://instance.gnusocial.test/tags/tag']],
            'published'    => '2026-12-12T00:00:00Z',
            'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc'           => [],
        ])));
        DB::flush();
        $client->loginUser($user);
        foreach (['repeat' => NoteRepeat::class, 'favour' => NoteFavourite::class] as $action => $entity) {
            $column  = $action === 'repeat' ? 'repeat_of' : 'note_id';
            $crawler = $client->request('GET', "/object/note/{$note->getUuid()}/{$action}");
            static::assertResponseIsSuccessful();
            $client->submit($crawler->filter("form[name=add_{$action}], form[name=add_{$action}ite]")->form());
            static::assertResponseRedirects();
            static::assertSame(1, DB::count($entity, [$column => $note->getId(), 'actor_id' => $user->getId()]));
        }
        $subscription = DB::findOneBy(ActorSubscription::class, $ids);
        DB::remove($subscription);
        DB::flush();
        Cache::delete(Actor::cacheKeys($user->getId())['subscribers']);
    }

    public function testMentions()
    {
        static::bootKernel();
        $author = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $remote = Actor::getById(DB::findOneBy(ActivitypubActor::class, ['uri' => self::FOLLOWER])->getActorId());
        $html   = Formatting::linkifyMentionArray(['mentioned' => [$remote], 'type' => 'mention', 'text' => 'Someone', 'url' => $remote->getUri(), 'prefix' => '@']);
        static::assertStringContainsString(">@<span>{$remote->getNickname()}@instance.gnusocial.test</span></a>", $html);

        // With the language only where Mastodon expects it, or it would get the content twice
        [, $note] = Posting::storeLocalNote($author, 'in a language', 'text/plain', locale: 'en');
        $json     = json_decode(Model\Note::toJson($note), true);
        static::assertSame(['en' => $json['content']], $json['contentMap']);
        static::assertStringNotContainsString('@language', json_encode($json['@context']));
    }

    public function testInteractionsWithLocalNotes()
    {
        static::bootKernel();
        Queue::setMessageBus(self::recordingBus());
        $ap_actor = DB::findOneBy(ActivitypubActor::class, ['uri' => self::FOLLOWER]);
        $remote   = Actor::getById($ap_actor->getActorId());
        $author   = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $receive  = function (string $type, int $id, string|array $object) use ($ap_actor, $remote): void {
            $retry = [];
            Event::handle('QueueActivitypubInbox', [$ap_actor, $remote, Model::jsonToType(json_encode([
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id'       => "https://instance.gnusocial.test/{$type}/{$id}",
                'type'     => $type,
                'actor'    => self::FOLLOWER,
                'object'   => $object,
                'to'       => ['https://www.w3.org/ns/activitystreams#Public'],
                'cc'       => [],
            ])), &$retry]);
        };
        $verbs = fn (Note $note) => array_map(fn ($a) => $a->getVerb(), DB::findBy(Activity::class, ['object_type' => 'note', 'object_id' => $note->getId(), 'actor_id' => $remote->getId()], order_by: ['id' => 'ASC']));

        [, $note] = Posting::storeLocalNote($author, 'public', 'text/plain', locale: 'en');
        $receive('Like', 1, $note->getUrl());
        $receive('Announce', 1, $note->getUrl());
        static::assertSame(['favourite', 'repeat'], $verbs($note));

        $receive('Create', 1, [
            'id'           => 'https://instance.gnusocial.test/object/note/reply',
            'type'         => 'Note',
            'attributedTo' => self::FOLLOWER,
            'inReplyTo'    => $note->getUrl(),
            'content'      => '<p>reply</p>',
            'published'    => '2026-12-12T00:00:00Z',
            'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc'           => [$author->getUri()],
        ]);
        $reply = ActivityPub::getObjectByUri('https://instance.gnusocial.test/object/note/reply', try_online: false);
        static::assertSame([$note->getId(), $note->getConversationId()], [$reply->getReplyTo(), $reply->getConversationId()]);

        // These aren't for them, even if they guess the address
        foreach ([VisibilityScope::LOCAL, VisibilityScope::MESSAGE] as $i => $scope) {
            [, $note] = Posting::storeLocalNote($author, 'restricted', 'text/plain', locale: 'en', scope: $scope);
            foreach (['Like', 'Announce'] as $type) {
                try {
                    $receive($type, 10 + $i, $note->getUrl());
                    static::fail("{$type} of a restricted note was accepted");
                } catch (ClientException $e) {
                    static::assertSame(403, $e->getCode());
                }
            }
            static::assertSame([], $verbs($note));
        }
    }

    public function testFollow()
    {
        $client   = static::createClient();
        $client->disableReboot();
        $key      = openssl_pkey_new(['private_key_bits' => 2048]);
        $ap_actor = DB::findOneBy(ActivitypubActor::class, ['uri' => self::FOLLOWER]);
        $rsa      = DB::findOneBy(ActivitypubRsa::class, ['actor_id' => $ap_actor->getActorId()]);
        $original = $rsa->getPublicKey();
        $rsa->setPublicKey(openssl_pkey_get_details($key)['key']);
        DB::persist($rsa);
        DB::flush();
        openssl_pkey_export($key, $private);

        $followed = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $group    = DB::findOneBy('local_group', ['nickname' => 'taken_public_group'])->getActor()->getUuid();
        $make     = fn (int $id) => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => "https://instance.gnusocial.test/follows/{$id}",
            'type'     => 'Follow',
            'actor'    => self::FOLLOWER,
            'object'   => $followed->getUri(),
        ];

        // The signature includes the path, which isn't the same for each inbox
        foreach (['/inbox.json', "/actor/{$followed->getUuid()}/inbox.json", "/actor/{$group}/inbox.json"] as $path) {
            static::assertSame(202, self::post($client, $path, $make(1), $private), $path . " " . $client->getResponse()->getContent());
        }
        static::assertSame(404, self::post($client, '/actor/9999999/inbox.json', $make(1), $private));

        // As in RFC 9421
        $body   = json_encode($make(1), \JSON_UNESCAPED_SLASHES);
        $server = Common::config('site', 'server') ?: 'localhost';
        $send   = function (string $body, string $digest_of, int $created, string $covered = '"@method" "@target-uri" "content-digest"') use ($client, $server, $private): int {
            $digest = 'sha-256=:' . base64_encode(hash('sha256', $digest_of, true)) . ':';
            $params = "({$covered});created={$created};keyid=\"" . self::FOLLOWER . '#main-key";alg="rsa-v1_5-sha256"';
            $values = ['"@method"' => 'POST', '"@target-uri"' => \App\Core\Router::url('activitypub_inbox', type: \App\Core\Router::ABSOLUTE_URL), '"content-digest"' => $digest];
            $lines  = array_map(fn (string $name) => "{$name}: {$values[$name]}", explode(' ', $covered));
            openssl_sign(implode("\n", [...$lines, "\"@signature-params\": {$params}"]), $signature, $private, \OPENSSL_ALGO_SHA256);
            $client->request('POST', '/inbox.json', server: [
                'HTTP_HOST'            => $server,
                'HTTP_CONTENT_DIGEST'  => $digest,
                'HTTP_SIGNATURE_INPUT' => "sig1={$params}",
                'HTTP_SIGNATURE'       => 'sig1=:' . base64_encode($signature) . ':',
            ], content: $body);
            return $client->getResponse()->getStatusCode();
        };
        static::assertSame(202, $send($body, $body, time()), $client->getResponse()->getContent());
        static::assertSame(401, $send($body, 'another', time()));
        static::assertSame(401, $send($body, $body, time() - 24 * 3600));
        static::assertSame(401, $send($body, $body, time(), '"@method" "content-digest"'));

        $bus = self::recordingBus();
        Queue::setMessageBus($bus);
        $ap_actor = DB::findOneBy(ActivitypubActor::class, ['uri' => self::FOLLOWER]);
        $follower = Actor::getById($ap_actor->getActorId());
        $process  = function (array $activity) use ($bus, $ap_actor, $follower): array {
            $bus->messages = [];
            $retry         = [];
            Event::handle('QueueActivitypubInbox', [$ap_actor, $follower, Model::jsonToType(json_encode($activity)), &$retry]);
            return array_values(array_filter($bus->messages, fn ($m) => $m->queue === 'ActivitypubAccept'));
        };
        $ids        = ['subscriber_id' => $follower->getId(), 'subscribed_id' => $followed->getId()];
        $subscribed = fn () => DB::count(ActorSubscription::class, $ids);

        // It's shown to who was followed
        $show = function () use ($client): string {
            $client->loginUser(DB::findOneBy('local_user', ['nickname' => 'some_user']));
            $client->request('GET', '/feed/notifications');
            static::assertResponseIsSuccessful();
            return $client->getResponse()->getContent();
        };

        // Cancelled before we got it, which must not be taken as a follow
        $undo = fn (int $id) => ['id' => "https://instance.gnusocial.test/follows/{$id}/undo", 'type' => 'Undo', 'actor' => self::FOLLOWER, 'object' => $make($id)];
        static::assertSame([], $process($undo(0)));
        static::assertSame(0, $subscribed());

        // The second time, as if the other server had not got our answer
        $before = DB::count(Notification::class, ['target_id' => $followed->getId()]);
        foreach ([1, 2] as $id) {
            $accepts = $process($make($id));
            static::assertCount(1, $accepts);
            static::assertSame(1, $subscribed());
            static::assertSame($before + 1, DB::count(Notification::class, ['target_id' => $followed->getId()]));
            [$sender, $json, $inbox] = $accepts[0]->payload;
            $accept                  = json_decode($json, true);
            static::assertSame($followed->getId(), $sender->getId());
            static::assertSame($ap_actor->getInboxUri(), $inbox);
            static::assertSame(['Accept', $followed->getUri(), $make($id)['id']], [$accept['type'], $accept['actor'], $accept['object']['id']]);
        }

        static::assertStringContainsString('new-subscriptions', $show());
        Queue::setMessageBus($bus);

        // Delivering it, signed by who was followed
        $property = new ReflectionProperty(HTTPClient::class, 'client');
        $old      = $property->getValue();
        $sent     = [];
        $property->setValue(null, new MockHttpClient(function (string $method, string $url, array $options) use (&$sent) {
            $sent[] = [$method, $url, $options['body'], implode("\n", $options['headers'])];
            return new MockResponse('', ['http_code' => 202]);
        }));
        try {
            $retry = [];
            Event::handle('QueueActivitypubAccept', [...$accepts[0]->payload, &$retry]);
        } finally {
            $property->setValue(null, $old);
        }
        static::assertCount(1, $sent);
        static::assertSame(['POST', $inbox, $json], \array_slice($sent[0], 0, 3));
        static::assertStringContainsString("keyId=\"{$followed->getUri()}#public-key\"", $sent[0][3]);

        // Being told that a follow of ours was accepted needs nothing from us
        static::assertSame([], $process(['id' => 'https://instance.gnusocial.test/accepts/1', 'type' => 'Accept', 'actor' => self::FOLLOWER, 'object' => $make(2)]));

        static::assertSame([], $process($undo(2)));
        static::assertSame(0, $subscribed());
        static::assertStringNotContainsString('new-subscriptions', $show());

        // Under another URI than the one we know
        Queue::setMessageBus($bus);
        $process($make(3));
        static::assertSame(1, $subscribed());
        $process($undo(4));
        static::assertSame(0, $subscribed());

        // Other tests check it
        $rsa = DB::findOneBy(ActivitypubRsa::class, ['actor_id' => $ap_actor->getActorId()]);
        $rsa->setPublicKey($original);
        DB::persist($rsa);
        DB::flush();
    }
}
