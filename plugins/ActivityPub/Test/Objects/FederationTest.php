<?php

declare(strict_types = 1);

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\DB;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Component\Collection\Collection;
use Component\FreeNetwork\Util\LinkHeader;
use Component\Posting\Posting;
use Plugin\ActivityPub\Entity\ActivitypubPendingReply;
use Plugin\ActivityPub\Util\Model\Note as ModelNote;

class FederationTest extends GNUsocialTestCase
{
    private const ACCEPT = ['HTTP_ACCEPT' => 'application/activity+json'];

    private static function author(): Actor
    {
        return DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
    }

    public function testLinkHeader()
    {
        $links = LinkHeader::parse([
            '<https://example.org/a?b=1,2>; rel="lrdd next"; type="application/xrd+xml"; title="a, \"b\"; c", </rel>; rel=prev',
            '<https://example.org/c>',
        ]);
        static::assertSame(['https://example.org/a?b=1,2', '/rel', 'https://example.org/c'], array_map(fn ($l) => $l->href, $links));
        static::assertSame(['lrdd next', 'prev', ''], array_map(fn ($l) => $l->rel, $links));
        static::assertSame(['application/xrd+xml', null, null], array_map(fn ($l) => $l->type, $links));
        static::assertSame('a, "b"; c', $links[0]->params['title']);
        static::assertSame([], LinkHeader::parse('garbage'));
    }

    public function testLocalPaths()
    {
        static::bootKernel();
        $id = self::author()->getId();
        foreach (['/actor/' . self::author()->getUuid(), '/@some_user'] as $path) {
            static::assertSame($id, Actor::getByLocalPath($path)?->getId(), $path);
        }
        foreach (['/', '/@nobody_here', '/feed/public', '/nothing/here', '/actor/9999999', "/actor/{$id}"] as $path) {
            static::assertNull(Actor::getByLocalPath($path), $path);
        }
    }

    public function testWebfinger()
    {
        $client = static::createClient();
        $server = Common::config('site', 'server');
        $group  = DB::findOneBy('local_group', ['nickname' => 'taken_public_group'])->getNickname();
        foreach (['some_user' => 200, $group => 200, 'nobody_here' => 404] as $nickname => $status) {
            $client->request('GET', "/.well-known/webfinger?resource=acct:{$nickname}@{$server}");
            static::assertResponseStatusCodeSame($status, $nickname);
            if ($status === 200) {
                static::assertStringContainsString("acct:{$nickname}@{$server}", stripslashes($client->getResponse()->getContent()));
            }
        }
    }

    public function testDiscovery()
    {
        $client = static::createClient();
        $server = Common::config('site', 'server');
        $get    = function (string $url, int $status, ?string $type = null) use ($client): string {
            $client->request('GET', $url);
            static::assertResponseStatusCodeSame($status, $url);
            if (!\is_null($type)) {
                static::assertResponseHeaderSame('content-type', "application/{$type}", $url);
            }
            return stripslashes($client->getResponse()->getContent());
        };
        $get('/.well-known/webfinger', 400);
        $get('/.well-known/webfinger?resource=acct:someone@elsewhere.example.org', 404);
        static::assertStringContainsString('template="http', $get('/.well-known/host-meta', 200, 'xrd+xml'));
        static::assertStringContainsString('"template":"http', $get('/.well-known/host-meta.json', 200, 'jrd+json'));
        static::assertStringContainsString("<Subject>acct:some_user@{$server}</Subject>", $get("/.well-known/webfinger.xml?resource=acct:some_user@{$server}", 200, 'xrd+xml'));
        static::assertStringContainsString("<Subject>acct:admin@{$server}</Subject>", $get('/main/ownerxrd', 200, 'xrd+xml'));

        [, $note] = Posting::storeLocalNote(self::author(), 'discover me', 'text/plain', locale: 'en');
        static::assertStringContainsString($note->getUrl(), $get('/.well-known/webfinger?resource=' . urlencode($note->getUrl()), 200, 'jrd+json'));
        [, $private] = Posting::storeLocalNote(self::author(), 'not me', 'text/plain', locale: 'en', scope: VisibilityScope::MESSAGE);
        $get('/.well-known/webfinger?resource=' . urlencode($private->getUrl()), 404);
    }

    public function testMentionsOfNobody()
    {
        static::bootKernel();
        $old = Common::config('site', 'server');
        Common::setConfig('site', 'server', $server = 'social.example.org', transient: true);
        [, $note, $attentions] = Posting::storeLocalNote(self::author(), "hi @nobody_here@{$server} @{$server}/nothing @{$server}/@admin", 'text/plain', locale: 'en');
        Common::setConfig('site', 'server', $old, transient: true);
        static::assertNotNull($note);
        static::assertArrayHasKey(DB::findOneBy(Actor::class, ['nickname' => 'admin', 'is_local' => true])->getId(), $attentions);
    }

    public function testOutbox()
    {
        $client = static::createClient();
        $id     = self::author()->getId();
        for ($i = 0; $i < 3; ++$i) {
            Posting::storeLocalNote(self::author(), "outbox {$i}", 'text/plain', locale: 'en');
        }
        $get = function (string $url) use ($client): array {
            $client->request('GET', $url, server: self::ACCEPT);
            static::assertResponseIsSuccessful();
            return json_decode($client->getResponse()->getContent(), true);
        };
        $total = DB::count(Activity::class, ['actor_id' => $id]);
        $root  = $get("/actor/" . self::author()->getUuid() . "/outbox.json");
        static::assertSame(['OrderedCollection', $total], [$root['type'], $root['totalItems']]);
        $items = [];
        for ($next = $root['first'], $prev = null; !\is_null($next); $next = $page['next'] ?? null) {
            $page = $get($next);
            static::assertSame('OrderedCollectionPage', $page['type']);
            static::assertSame($root['id'], $page['partOf']);
            static::assertSame($prev, $page['prev'] ?? null);
            $prev  = $page['id'];
            $items = [...$items, ...$page['orderedItems']];
        }
        static::assertCount($total, array_unique($items));
    }

    public function testPrivateActivity()
    {
        $client     = static::createClient();
        [$activity] = Posting::storeLocalNote(self::author(), 'a private one', 'text/plain', locale: 'en', scope: VisibilityScope::ADDRESSEE);
        foreach ([[], self::ACCEPT] as $headers) {
            $client->request('GET', "/activity/{$activity->getUuid()}", server: $headers);
            static::assertResponseStatusCodeSame(401);
        }
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']));
        $client->request('GET', "/activity/{$activity->getUuid()}");
        static::assertResponseIsSuccessful();
    }

    public function testPendingReply()
    {
        static::bootKernel();
        $author = 'https://instance.gnusocial.test/actor/42';
        $make   = function (int $id, ?string $parent = null) use ($author): Note {
            $note = ModelNote::fromJson(json_encode([
                '@context'     => 'https://www.w3.org/ns/activitystreams',
                'type'         => 'Note',
                'id'           => "https://instance.gnusocial.test/object/note/{$id}",
                'published'    => '2022-03-01T18:19:51+00:00',
                'attributedTo' => $author,
                'inReplyTo'    => $parent,
                'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
                'cc'           => [],
                'content'      => "<p>note {$id} <a href=\"https://instance.gnusocial.test/tag/x\">#x</a></p>",
                'tag'          => [['type' => 'Hashtag', 'name' => '#x', 'href' => 'https://instance.gnusocial.test/tag/x']],
            ]));
            DB::flush();
            return $note;
        };
        $reply  = $make(90002, 'https://instance.gnusocial.test/object/note/90001');
        $nested = $make(90003, 'https://instance.gnusocial.test/object/note/90002');
        static::assertNull($reply->getReplyTo());
        static::assertSame($reply->getId(), $nested->getReplyTo());
        static::assertNotNull(DB::findOneBy(ActivitypubPendingReply::class, ['note_id' => $reply->getId()], return_null: true));

        $parent = $make(90001);
        static::assertSame($parent->getId(), $reply->getReplyTo());
        static::assertSame($parent->getConversationId(), $reply->getConversationId());
        static::assertSame($parent->getConversationId(), $nested->getConversationId());
        static::assertSame(1, $parent->getRepliesCount());
        static::assertNull(DB::findOneBy(ActivitypubPendingReply::class, ['note_id' => $reply->getId()], return_null: true));
    }

    public function testFediverseQuery()
    {
        static::bootKernel();
        $uri   = 'https://instance.gnusocial.test/object/note/1340'; // From the fixtures
        $found = Collection::query("fediverse:{$uri}", 1, 'en', self::author());
        static::assertSame([$uri], array_map(fn (Note $n) => $n->getUrl(), $found['notes']));
        $found = Collection::query('fediverse:https://instance.gnusocial.test/actor/42', 1, 'en', self::author());
        static::assertCount(1, $found['actors']);
        static::assertSame([], Collection::query("fediverse:{$uri}", 1, 'en')['notes']);
    }
}
