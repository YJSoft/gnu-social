<?php

declare(strict_types = 1);

namespace Component\Collection\tests;

use App\Core\DB;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Component\Collection\Collection;
use Component\Posting\Posting;

class CollectionTest extends GNUsocialTestCase
{
    private static ?Actor $author = null;
    private static ?Note $tagged  = null;

    private static function post(string $content, ?VisibilityScope $scope = null, array $attentions = [], ?Note $reply_to = null): Note
    {
        self::$author ??= DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        return Posting::storeLocalNote(self::$author, $content, 'text/plain', locale: 'en', scope: $scope, attentions: $attentions, reply_to: $reply_to)[1];
    }

    private static function search(string $query, ?Actor $actor = null, int $page = 1): array
    {
        return array_map(fn (Note $n) => $n->getContent(), Collection::query($query, $page, 'en', $actor)['notes']);
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['qfirst Red apple', 'qfirst green apple pie', 'qfirst red wine 한국어', 'qfirst pie'] as $content) {
            self::post($content);
        }
        self::$tagged = self::post('qtag #Great_Tag');
    }

    public function testQueryLanguage()
    {
        $apple_pie = 'qfirst green apple pie';
        $red_apple = 'qfirst Red apple';
        $red_wine  = 'qfirst red wine 한국어';
        $pie       = 'qfirst pie';
        foreach ([
            'qfirst red'                     => [$red_wine, $red_apple], // not case sensitive
            'red apple qfirst'               => [$red_apple], // any order
            '"apple pie"'                    => [$apple_pie],
            '"pie apple"'                    => [],
            'qfirst & (wine OR pie)'         => [$pie, $red_wine, $apple_pie],
            'qfirst AND wine | "apple pie"'  => [$red_wine, $apple_pie],
            '한국어'                            => [$red_wine],
            'qfirst ((red) apple'            => [$red_apple], // Invalid ones are lenient
            ')qfirst pie) apple'             => [$apple_pie],
            'qfirst &&'                      => [$pie, $red_wine, $apple_pie, $red_apple],
            ''                               => [],
            '()|"'                           => [],
        ] as $query => $expected) {
            static::assertSame($expected, self::search((string) $query), (string) $query);
        }
    }

    public function testSearchActors()
    {
        $actors = Collection::query('SOME_us', 1, 'en')['actors'];
        static::assertContains('some_user', array_map(fn (Actor $a) => $a->getNickname(), $actors));
    }

    public function testSearchByTagAndType()
    {
        self::$tagged ??= self::post('qtag #Great_Tag');
        self::$author->addSelfTags(['qartist']);
        DB::flush();
        $actors = fn (string $query) => array_map(fn (Actor $a) => $a->getNickname(), Collection::query($query, 1, 'en')['actors']);
        foreach (['people:#qartist', 'actor:#qartist', 'actor_tags:#qartist'] as $query) {
            static::assertSame(['some_user'], $actors($query), $query);
            static::assertSame([], self::search($query), $query);
        }
        static::assertSame(['qtag #Great_Tag'], self::search('note_actor_tags:#qartist qtag tag:#great_tag'));
        static::assertSame([], self::search('note_actor_tags:#qother'));
        static::assertSame(['qtag #Great_Tag'], self::search('note_tags:#great_tag'));
        static::assertSame([], $actors('tag:#great_tag'));
        static::assertContains('some_user', $actors('some_us actor-types:person'));
        static::assertSame([], $actors('some_us actor-types:group'));
        static::assertContains('some_user', $actors('some_us actor-local:true'));
        static::assertSame([], $actors('some_us actor-local:false'));
    }

    public function testPages()
    {
        $old = Common::config('feeds', 'entries_per_page');
        Common::setConfig('feeds', 'entries_per_page', 3, transient: true);
        try {
            $first = Collection::query('qfirst', 1, 'en');
            static::assertCount(3, $first['notes']);
            static::assertTrue($first['has_more']);
            $second = Collection::query('qfirst', 2, 'en');
            static::assertCount(1, $second['notes']);
            static::assertFalse($second['has_more']);
            static::assertCount(4, Collection::query('qfirst', 1, 'en', per_page: 0)['notes']);
        } finally {
            Common::setConfig('feeds', 'entries_per_page', $old, transient: true);
        }
    }

    public function testScope()
    {
        $admin  = DB::findOneBy(Actor::class, ['nickname' => 'admin', 'is_local' => true]);
        $parent = self::post('qsecret public');
        self::post('qsecret private reply', VisibilityScope::ADDRESSEE, [$admin], $parent);
        static::assertSame(['qsecret public'], self::search('qsecret'));
        static::assertSame(['qsecret public'], self::search('qsecret', DB::findOneBy(Actor::class, ['nickname' => 'form_account_test_user'])));
        static::assertCount(2, self::search('qsecret', self::$author));
        static::assertCount(2, self::search('qsecret', $admin));

        $client = static::createClient();
        $client->request('GET', '/feed/public');
        static::assertResponseIsSuccessful();
        static::assertStringContainsString('qsecret public', $client->getResponse()->getContent());
        static::assertStringNotContainsString('qsecret private reply', $client->getResponse()->getContent());
    }

    public function testFeeds()
    {
        self::post('qtag without it');
        self::$tagged ??= self::post('qtag #Great_Tag');
        $client = static::createClient();
        $client->request('GET', '/note-tag/Great_Tag');
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('.notes', 'qtag #Great_Tag');
        $client->request('GET', '/note-tag/great_tag');
        static::assertSelectorTextNotContains('.notes', 'qtag');
        $client->request('GET', '/note-tag/great_tag?canonical=true&locale=en');
        static::assertSelectorTextContains('.notes', 'qtag #Great_Tag');
        $client->request('GET', '/note-tags/Great_Tag,other');
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('.feed-header h1', 'Great_Tag and other');

        $client->request('GET', '/search?q=qtag&note-types=tag');
        static::assertSelectorTextContains('.notes', 'qtag #Great_Tag');
        static::assertStringNotContainsString('qtag without it', $client->getCrawler()->filter('.notes')->text());

        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']));
        foreach (['/feed/public', '/feed/home', '/feed/notifications', '/feed/clique', '/feed/federated', '/@some_user', '/@some_user/favourites', '/@some_user/pinned_notes', '/note-tag/Great_Tag', '/search'] as $url) {
            $client->request('GET', $url);
            static::assertResponseIsSuccessful($url);
        }
    }
}
