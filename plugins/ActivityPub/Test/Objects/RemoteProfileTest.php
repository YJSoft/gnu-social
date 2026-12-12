<?php

declare(strict_types = 1);

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\DB;
use App\Core\Event;
use App\Core\HTTPClient;
use App\Entity\Actor;
use App\Util\GNUsocialTestCase;
use Component\Avatar\Entity\Avatar;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Model;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RemoteProfileTest extends GNUsocialTestCase
{
    private const ACTOR = 'https://instance.gnusocial.test/actor/42'; // From the fixtures

    private static function document(string $uri, array $extra): array
    {
        return [
            '@context'          => 'https://www.w3.org/ns/activitystreams',
            'id'                => $uri,
            'type'              => 'Person',
            'preferredUsername' => 'remote',
            'inbox'             => "{$uri}/inbox",
            'outbox'            => "{$uri}/outbox",
            'url'               => $uri,
            'publicKey'         => ['id' => "{$uri}#key", 'owner' => $uri, 'publicKeyPem' => 'a key'],
            ...$extra,
        ];
    }

    private static function image(int $red): string
    {
        $img = imagecreatetruecolor(40, 40);
        imagefill($img, 0, 0, imagecolorallocate($img, $red, 1, 2));
        ob_start();
        imagepng($img);
        return ob_get_clean();
    }

    public function testUpdates()
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->request('GET', '/feed/public');
        $files    = [];
        $property = new ReflectionProperty(HTTPClient::class, 'client');
        $old      = $property->getValue();
        $property->setValue(null, new MockHttpClient(function (string $method, string $url) use (&$files) {
            [$type, $content] = $files[$url] ?? ['text/plain', null];
            return new MockResponse($content ?? '', ['http_code' => \is_null($content) ? 404 : 200, 'response_headers' => ['content-type' => $type]]);
        }));
        $serve = function (string $uri, array $extra) use (&$files) {
            $files[$uri] = ['application/activity+json', json_encode(self::document($uri, $extra))];
        };

        try {
            $ap_actor = DB::findOneBy(ActivitypubActor::class, ['uri' => self::ACTOR]);
            $id       = $ap_actor->getActorId();
            $uuid     = Actor::getById($id)->getUuid(); // And now it's in the cache
            $update   = function (string $actor) use ($ap_actor, $id): void {
                static $n = 0;
                $retry    = [];
                Event::handle('QueueActivitypubInbox', [$ap_actor, Actor::getById($id), Model::jsonToType(json_encode([
                    '@context' => 'https://www.w3.org/ns/activitystreams',
                    'id'       => self::ACTOR . '#updates/' . ++$n,
                    'type'     => 'Update',
                    'actor'    => $actor,
                    'object'   => self::document(self::ACTOR, ['name' => 'Not to be trusted']),
                ])), &$retry]);
                DB::clear();
            };

            $files['https://files.example.org/1.png'] = ['image/png', self::image(10)];
            $serve(self::ACTOR, [
                'name'       => 'New name',
                'summary'    => '<p>About me</p>',
                'icon'       => ['type' => 'Image', 'mediaType' => 'image/png', 'url' => 'https://files.example.org/1.png'],
                'attachment' => [
                    ['type' => 'PropertyValue', 'name' => 'Site', 'value' => '<a href="https://example.org/?a=1&amp;b=2" rel="me"><span>example.org</span></a>'],
                    ['type' => 'PropertyValue', 'name' => 'Bad <b>link</b>', 'value' => '<a href="javascript:alert(1)">click</a><script>x</script>'],
                    ['type' => 'PropertyValue', 'name' => 'Text', 'value' => '1 &lt; 2'],
                ],
            ]);
            $update(self::ACTOR);
            $actor = Actor::getById($id);
            static::assertSame(['New name', '<p>About me</p>', $uuid], [$actor->getFullname(), $actor->getBio(), $actor->getUuid()]);
            $first = DB::findOneBy(Avatar::class, ['actor_id' => $id])->getAttachmentId();

            $client->request('GET', "/person/{$uuid}");
            static::assertResponseIsSuccessful();
            static::assertSelectorTextContains('.profile-main .profile-bio', 'About me');
            static::assertStringContainsString("/actor/{$uuid}/avatar", $client->getCrawler()->filter('.profile-main .profile-avatar')->attr('src'));
            $fields = $client->getCrawler()->filter('.profile-main .profile-fields');
            static::assertSame(['Site', 'Bad link', 'Text'], $fields->filter('dt')->each(fn ($e) => $e->text()));
            static::assertSame('1 < 2', $fields->filter('dd')->last()->text());
            static::assertSame(['https://example.org/?a=1&b=2'], $fields->filter('a')->each(fn ($e) => $e->attr('href')));

            // With another image, and then without any
            $files['https://files.example.org/2.png'] = ['image/png', self::image(20)];
            $serve(self::ACTOR, ['name' => 'Newer name', 'icon' => [['type' => 'Image', 'url' => 'https://files.example.org/2.png']]]);
            $update(self::ACTOR);
            static::assertSame('Newer name', Actor::getById($id)->getFullname());
            static::assertNotSame($first, DB::findOneBy(Avatar::class, ['actor_id' => $id])->getAttachmentId());
            $serve(self::ACTOR, ['name' => 'No image']);
            $update(self::ACTOR);
            static::assertNull(DB::findOneBy(Avatar::class, ['actor_id' => $id], return_null: true));
            static::assertNull(DB::findOneBy(ActivitypubActor::class, ['actor_id' => $id])->getFields());

            // The bots of Mastodon
            $serve('https://bots.example.org/bot', ['type' => 'Service', 'name' => 'A bot']);
            static::assertTrue(Explorer::getOneFromUri('https://bots.example.org/bot')->isBot());
        } finally {
            $property->setValue(null, $old);
        }
    }
}
