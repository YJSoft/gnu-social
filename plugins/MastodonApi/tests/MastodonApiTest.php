<?php

declare(strict_types = 1);

namespace Plugin\MastodonApi\tests;

use App\Core\DB;
use App\Core\VisibilityScope;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;
use Component\Subscription\Entity\ActorSubscription;
use Plugin\MastodonApi\Util\Id;
use Plugin\OAuth2\Entity\Client;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class MastodonApiTest extends GNUsocialTestCase
{
    private KernelBrowser $client;

    private static function user(string $nickname): LocalUser
    {
        return DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
    }

    private static function token(string $nickname, string $scopes = 'read write follow'): string
    {
        $app   = Client::register(['client_name' => 'Test', 'redirect_uris' => 'urn:ietf:wg:oauth:2.0:oob', 'scopes' => $scopes], self::user($nickname)->getId());
        $token = $app->createOwnToken();
        DB::flush();
        return $token->getId();
    }

    private function call(string $method, string $path, array $args = [], ?string $token = null, int $status = 200, array $headers = [], array $files = []): array
    {
        $this->client->request($method, "/api/{$path}", $args, $files, [...$headers, ...(\is_null($token) ? [] : ['HTTP_AUTHORIZATION' => "Bearer {$token}"])]);
        $content = $this->client->getResponse()->getContent();
        static::assertSame($status, $this->client->getResponse()->getStatusCode(), "{$method} {$path}: " . mb_substr((string) $content, 0, 2000));
        return json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->request('GET', '/feed/public');
    }

    public function testAccess()
    {
        static::assertStringStartsWith('4.', $this->call('GET', 'v1/instance')['version']);
        static::assertArrayHasKey('configuration', $this->call('GET', 'v2/instance'));
        static::assertSame([], $this->call('GET', 'v1/custom_emojis'));
        static::assertSame('*', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->client->request('OPTIONS', '/api/v1/statuses');
        static::assertResponseStatusCodeSame(204);

        static::assertSame(['error' => 'The access token is invalid'], $this->call('GET', 'v1/timelines/home', status: 401));
        $this->call('GET', 'v1/timelines/home', token: 'wrong', status: 401);
        $this->call('GET', 'v1/instance', token: 'wrong', status: 401);
        static::assertArrayHasKey('error', $this->call('GET', 'v1/nothing', status: 404));
        $this->call('GET', 'v1/statuses/1', status: 404);

        // Being logged in isn't enough, or other sites could use it
        $this->client->loginUser(self::user('taken_user'));
        $this->call('GET', 'v1/accounts/verify_credentials', status: 401);

        $read = self::token('taken_user', 'read:accounts');
        static::assertSame('taken_user', $this->call('GET', 'v1/accounts/verify_credentials', token: $read)['acct']);
        // Some applications always say it's JSON, even when there's nothing
        $this->call('GET', 'v1/accounts/verify_credentials', token: $read, headers: ['CONTENT_TYPE' => 'application/json']);
        $this->call('GET', 'v1/timelines/home', token: $read, status: 403);
        $this->call('POST', 'v1/statuses', ['status' => 'No'], $read, 403);
    }

    public function testStatuses()
    {
        $mine  = self::token('taken_user');
        $other = self::token('form_personal_info_test_user');

        $this->call('POST', 'v1/statuses', token: $mine, status: 422);
        $this->call('POST', 'v1/statuses', ['status' => 'a', 'visibility' => 'private'], $mine, 422);
        $post = fn (array $args = []) => $this->call('POST', 'v1/statuses', ['status' => 'Hello #api <b>', ...$args], $mine, headers: ['HTTP_IDEMPOTENCY_KEY' => 'key']);
        $note = $post();
        static::assertSame($note['id'], $post()['id']);
        static::assertSame(['public', 'taken_user', 'api'], [$note['visibility'], $note['account']['acct'], $note['tags'][0]['name']]);
        static::assertStringNotContainsString('<b>', $note['content']);
        static::assertSame($note['id'], $this->call('GET', "v1/statuses/{$note['id']}")['id']);

        // Conversations
        $reply   = $this->call('POST', 'v1/statuses', ['status' => '@taken_user answer', 'in_reply_to_id' => $note['id']], $other);
        $context = $this->call('GET', "v1/statuses/{$reply['id']}/context");
        static::assertSame([$note['id']], array_column($context['ancestors'], 'id'));
        static::assertSame([$reply['id']], array_column($this->call('GET', "v1/statuses/{$note['id']}/context")['descendants'], 'id'));

        // Interactions
        $liked = $this->call('POST', "v1/statuses/{$note['id']}/favourite", token: $other);
        static::assertSame([true, 1], [$liked['favourited'], $liked['favourites_count']]);
        static::assertContains($note['id'], array_column($this->call('GET', 'v1/favourites', token: $other), 'id'));
        static::assertSame(['form_personal_info_test_user'], array_column($this->call('GET', "v1/statuses/{$note['id']}/favourited_by"), 'acct'));
        $repeat = $this->call('POST', "v1/statuses/{$note['id']}/reblog", token: $other);
        static::assertSame([$note['id'], true, 1], [$repeat['reblog']['id'], $repeat['reblog']['reblogged'], $repeat['reblog']['reblogs_count']]);
        $this->call('POST', "v1/accounts/{$note['account']['id']}/follow", token: $other);

        $notifications = $this->call('GET', 'v1/notifications', token: $mine);
        $types         = array_column($notifications, 'type');
        sort($types);
        static::assertSame(['favourite', 'follow', 'mention', 'reblog'], array_values(array_unique($types)));
        static::assertSame(['favourite'], array_values(array_unique(array_column($this->call('GET', 'v1/notifications', ['types' => ['favourite']], $mine), 'type'))));
        $this->call('GET', "v1/notifications/{$notifications[0]['id']}", token: $mine);
        $this->call('GET', "v1/notifications/{$notifications[0]['id']}", token: $other, status: 404);

        // The author of what's liked or repeated can also be subscribed to who does it
        $this->call('POST', "v1/accounts/{$reply['account']['id']}/follow", token: $mine);
        $other_id = $this->call('POST', 'v1/statuses', ['status' => 'Another'], $mine)['id'];
        foreach (['favourite', 'unfavourite', 'reblog', 'unreblog'] as $action) {
            $this->call('POST', "v1/statuses/{$other_id}/{$action}", token: $other);
        }
        $this->call('POST', "v1/accounts/{$reply['account']['id']}/unfollow", token: $mine);

        // Those that were undone
        static::assertFalse($this->call('POST', "v1/statuses/{$note['id']}/unfavourite", token: $other)['favourited']);
        static::assertSame(0, $this->call('POST', "v1/statuses/{$note['id']}/unreblog", token: $other)['reblogs_count']);
        static::assertFalse($this->call('POST', "v1/accounts/{$note['account']['id']}/unfollow", token: $other)['following']);
        static::assertNotContains('favourite', array_column($this->call('GET', 'v1/notifications', token: $mine), 'type'));
        $this->call('POST', 'v1/notifications/clear', token: $mine);
        static::assertSame([], $this->call('GET', 'v1/notifications', token: $mine));

        $this->call('DELETE', "v1/statuses/{$note['id']}", token: $other, status: 404);
        static::assertSame('Hello #api <b>', $this->call('DELETE', "v1/statuses/{$note['id']}", token: $mine)['text']);
        $this->call('GET', "v1/statuses/{$note['id']}", token: $mine, status: 404);
    }

    public function testTimelines()
    {
        $mine  = self::token('taken_user');
        $actor = self::user('taken_user')->getActor();
        $ids   = [];
        foreach (range(1, 5) as $i) {
            $ids[] = $this->call('POST', 'v1/statuses', ['status' => "Page {$i} #apipages", 'visibility' => 'local'], $mine)['id'];
        }
        $direct = $this->call('POST', 'v1/statuses', ['status' => 'Secret #apipages', 'visibility' => 'direct'], $mine);
        static::assertSame('direct', $direct['visibility']);
        $this->call('GET', "v1/statuses/{$direct['id']}", status: 404);

        // The order among those of the same second is also kept
        $first = array_column($this->call('GET', 'v1/timelines/tag/apipages', ['limit' => 2]), 'id');
        static::assertSame([$ids[4], $ids[3]], $first);
        static::assertMatchesRegularExpression('/max_id=' . $ids[3] . '>; rel="next"/', $this->client->getResponse()->headers->get('Link'));
        static::assertSame([$ids[2], $ids[1]], array_column($this->call('GET', 'v1/timelines/tag/apipages', ['limit' => 2, 'max_id' => $ids[3]]), 'id'));
        static::assertSame([$ids[2], $ids[1]], array_column($this->call('GET', 'v1/timelines/tag/apipages', ['limit' => 2, 'min_id' => $ids[0]]), 'id'));
        static::assertSame([$ids[4], $ids[3]], array_column($this->call('GET', 'v1/timelines/tag/apipages', ['limit' => 2, 'since_id' => $ids[0]]), 'id'));

        static::assertSame($direct['id'], $this->call('GET', 'v1/timelines/home', token: $mine)[0]['id']);
        static::assertNotContains($direct['id'], array_column($this->call('GET', 'v1/timelines/public', ['local' => 'true']), 'id'));
        $this->call('GET', 'v1/timelines/public', status: 422);
        $id = Id::of($actor);
        static::assertSame($ids[4], $this->call('GET', "v1/accounts/{$id}/statuses", ['exclude_replies' => 1, 'exclude_reblogs' => 1])[0]['id']);
        static::assertSame([], $this->call('GET', "v1/accounts/{$id}/statuses", ['only_media' => 'true']));

        $found = $this->call('GET', 'v2/search', ['q' => 'Page 3'], $mine);
        static::assertSame([$ids[2]], array_column($found['statuses'], 'id'));
        static::assertSame(['taken_user'], array_column($this->call('GET', 'v2/search', ['q' => '@taken_u', 'type' => 'accounts'], $mine)['accounts'], 'acct'));
    }

    public function testAccounts()
    {
        $mine            = self::token('taken_user');
        $actor           = self::user('taken_user')->getActor();
        $other           = self::user('form_personal_info_test_user')->getActor();
        [$id, $other_id] = [Id::of($actor), Id::of($other)];
        static::assertSame($id, $this->call('GET', 'v1/accounts/lookup', ['acct' => 'taken_user'])['id']);
        static::assertSame($id, $this->call('GET', "v1/accounts/{$id}")['id']);
        $this->call('GET', 'v1/accounts/lookup', ['acct' => 'no_one_here'], status: 404);

        static::assertTrue($this->call('POST', "v1/accounts/{$other_id}/follow", token: $mine)['following']);
        static::assertContains($id, array_column($this->call('GET', "v1/accounts/{$other_id}/followers"), 'id'));
        static::assertContains($other_id, array_column($this->call('GET', "v1/accounts/{$id}/following"), 'id'));
        static::assertTrue($this->call('GET', 'v1/accounts/relationships', ['id' => [$other_id]], $mine)[0]['following']);
        static::assertFalse($this->call('POST', "v1/accounts/{$other_id}/unfollow", token: $mine)['following']);
        $this->call('POST', "v1/accounts/{$id}/follow", token: $mine, status: 403);

        $old = [$actor->getFullname(), $actor->getBio()];
        $this->call('PATCH', 'v1/accounts/update_credentials', ['display_name' => 'New name', 'note' => 'About <me>'], $mine);
        $now = $this->call('GET', "v1/accounts/{$id}");
        static::assertSame('New name', $now['display_name']);
        static::assertStringNotContainsString('<me>', $now['note']);
        $this->call('PATCH', 'v1/accounts/update_credentials', ['display_name' => $old[0] ?? '', 'note' => $old[1] ?? ''], $mine);

        static::assertSame('public', $this->call('GET', 'v1/preferences', token: $mine)['posting:default:visibility']);
        $this->call('POST', 'v1/markers', ['home' => ['last_read_id' => '123']], $mine);
        static::assertSame('123', $this->call('GET', 'v1/markers', ['timeline' => ['home']], $mine)['home']['last_read_id']);
    }

    public function testMedia()
    {
        $mine = self::token('taken_user');
        $path = tempnam(sys_get_temp_dir(), 'api');
        $img  = imagecreatetruecolor(20, 10);
        imagefill($img, 0, 0, random_int(0, 0xFFFFFF));
        imagepng($img, $path);
        $media = $this->call('POST', 'v2/media', ['description' => 'A rectangle'], $mine, files: ['file' => new UploadedFile($path, 'a.png', 'image/png', test: true)]);
        static::assertSame(['image', 'A rectangle'], [$media['type'], $media['description']]);
        $this->call('GET', "v1/media/{$media['id']}", token: self::token('form_personal_info_test_user'), status: 404);
        $this->call('POST', 'v1/statuses', ['status' => 'a', 'media_ids' => [$media['id']]], self::token('form_personal_info_test_user'), 404);
        static::assertSame('Other', $this->call('PUT', "v1/media/{$media['id']}", ['description' => 'Other'], $mine)['description']);

        $note = $this->call('POST', 'v1/statuses', ['media_ids' => [$media['id']]], $mine);
        static::assertSame([$media['id'], 'Other'], [$note['media_attachments'][0]['id'], $note['media_attachments'][0]['description']]);
        $this->client->request('GET', parse_url($note['media_attachments'][0]['url'], \PHP_URL_PATH));
        static::assertResponseIsSuccessful();
        static::assertContains($note['id'], array_column($this->call('GET', "v1/accounts/{$note['account']['id']}/statuses", ['only_media' => '1']), 'id'));
    }

    public function testPrivateNotesArentSentToSubscribers()
    {
        $actor = self::user('taken_user')->getActor();
        $other = self::user('form_personal_info_test_user')->getActor();
        DB::persist(ActorSubscription::create(['subscriber_id' => $other->getId(), 'subscribed_id' => $actor->getId()]));
        DB::flush();
        static::assertArrayHasKey($other->getId(), Posting::storeLocalNote($actor, 'For everyone here', 'text/plain', scope: VisibilityScope::LOCAL)[2]);
        [, $note, $attentions] = Posting::storeLocalNote($actor, 'Only for someone', 'text/plain', scope: VisibilityScope::ADDRESSEE);
        static::assertSame([], $attentions);
        static::assertFalse($note->isVisibleTo($other));
        DB::removeBy(ActorSubscription::class, ['subscriber_id' => $other->getId(), 'subscribed_id' => $actor->getId()]);
        DB::flush();
    }
}
