<?php

declare(strict_types = 1);

namespace Plugin\CustomEmoji\tests;

use App\Core\DB;
use App\Core\HTTPClient;
use App\Core\VisibilityScope;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Model;
use Plugin\CustomEmoji\Entity\CustomEmoji;
use Plugin\CustomEmoji\Util\Emojis;
use Plugin\MastodonApi\Util\Present;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class CustomEmojiTest extends GNUsocialTestCase
{
    private const GIF = 'R0lGODlhAQABAIAAAP///wAAACwAAAAAAQABAAACAkQBADs=';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private mixed $old_client;
    private array $remote    = [];
    private array $requested = [];

    protected function setUp(): void
    {
        parent::setUp();
        parent::bootKernel();
        $this->old_client = (new ReflectionProperty(HTTPClient::class, 'client'))->getValue();
        $this->mock();
    }

    /**
     * Each request sets the real one again
     */
    private function mock(): void
    {
        (new ReflectionProperty(HTTPClient::class, 'client'))->setValue(null, new MockHttpClient(function (string $method, string $url) {
            $this->requested[] = $url;
            $answer            = $this->remote[$url] ?? null;
            if (str_contains($url, 'nowhere')) {
                throw new TransportException('Could not resolve host');
            }
            return \is_null($answer)
                ? new MockResponse('', ['http_code' => 404])
                : new MockResponse(\is_string($answer) ? $answer : json_encode($answer), ['response_headers' => ['Content-Type: application/activity+json']]);
        }));
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(HTTPClient::class, 'client'))->setValue(null, $this->old_client);
        parent::tearDown();
    }

    private static function tag(string $name, string $url, ?string $updated = null): array
    {
        return ['type' => 'Emoji', 'id' => "{$url}#id", 'name' => ":{$name}:", 'updated' => $updated, 'icon' => ['type' => 'Image', 'mediaType' => 'image/png', 'url' => $url]];
    }

    private function person(string $host, array $extra = []): string
    {
        $uri                = "https://{$host}/users/squid";
        $this->remote[$uri] = [
            '@context'          => 'https://www.w3.org/ns/activitystreams',
            'id'                => $uri,
            'type'              => 'Person',
            'preferredUsername' => 'squid',
            'inbox'             => "https://{$host}/inbox",
            'publicKey'         => ['id' => "{$uri}#main-key", 'owner' => $uri, 'publicKeyPem' => openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key']],
            ...$extra,
        ];
        return $uri;
    }

    private static function emoji(string $host, string $shortcode): ?CustomEmoji
    {
        return DB::findOneBy(CustomEmoji::class, ['host' => $host, 'shortcode' => $shortcode], return_null: true);
    }

    public function testRemote()
    {
        $this->remote['https://media.test/ink.png'] = base64_decode(self::PNG);
        $this->remote['https://media.test/kid.gif'] = base64_decode(self::GIF);
        $this->remote['https://media.test/bad.png'] = '<script>alert(1)</script>';
        $this->remote['https://media.test/big.png'] = base64_decode(self::PNG) . str_repeat("\0", (int) Common::config('customemoji', 'max_size'));

        $author = $this->person('emoji1.test', ['name' => 'Squid :kid:', 'summary' => '<p>:kid: &lt;b&gt;</p>', 'tag' => [self::tag('kid', 'https://media.test/kid.gif')]]);
        $json   = [
            '@context'     => 'https://www.w3.org/ns/activitystreams',
            'id'           => 'https://emoji1.test/notes/1',
            'type'         => 'Note',
            'attributedTo' => $author,
            'to'           => ['https://www.w3.org/ns/activitystreams#Public'],
            'content'      => '<p>:Main_Inkbrush_2D::Main_Inkbrush_2D: 10:30:45 :bad: :gone: :big: <code>:Main_Inkbrush_2D:</code> <a href="https://emoji1.test/:Main_Inkbrush_2D:">x</a></p>',
            'tag'          => [
                self::tag('Main_Inkbrush_2D', 'https://media.test/ink.png'),
                self::tag('bad', 'https://media.test/bad.png'),
                self::tag('big', 'https://media.test/big.png'),
                self::tag('gone', 'https://media.test/gone.png'),
                self::tag('nowhere', 'https://nowhere.test/a.png'),
                self::tag('"><script>', 'https://media.test/ink.png'),
                self::tag('internal', 'file:///etc/passwd'),
                ['type' => 'Emoji', 'name' => ':noicon:'],
            ],
        ];
        $note = DB::wrapInTransaction(fn () => Model\Note::fromJson(json_encode($json)));
        DB::flush();

        $ink = self::emoji('emoji1.test', 'Main_Inkbrush_2D');
        static::assertSame('image/png', $ink->getMimetype());
        static::assertFileExists(CustomEmoji::path($ink->getFilename()));
        static::assertSame(2, DB::count(CustomEmoji::class, ['host' => 'emoji1.test'])); // That and the one in the profile
        static::assertSame('image/gif', self::emoji('emoji1.test', 'kid')->getMimetype());

        // It's stored as it was
        static::assertStringContainsString('<p>:Main_Inkbrush_2D::Main_Inkbrush_2D:', $note->getRendered());
        $html = Emojis::render($note->getRendered(), $note);
        static::assertSame(2, mb_substr_count($html, '<img class="custom-emoji" src="/emoji/' . $ink->getFilename() . '" alt=":Main_Inkbrush_2D:"'));
        static::assertStringContainsString('10:30:45 :bad: :gone: :big: <code>:Main_Inkbrush_2D:</code>', $html);
        static::assertStringContainsString('href="https://emoji1.test/:Main_Inkbrush_2D:"', $html);

        // In the page, and only there's what's ours
        $client = static::createClient();
        $client->request('GET', '/feed/network');
        $client->request('GET', '/object/note/' . $note->getUuid());
        static::assertResponseIsSuccessful();
        static::assertSelectorCount(2, '.note-text img.custom-emoji');
        static::assertSelectorExists('.note-author-url img.custom-emoji[alt=":kid:"]');
        $client->request('GET', '/emoji/' . $ink->getFilename());
        static::assertResponseIsSuccessful();
        static::assertResponseHeaderSame('Content-Type', 'image/png');
        static::assertStringContainsString('sandbox', $client->getResponse()->headers->get('Content-Security-Policy'));
        $client->request('GET', '/emoji/' . str_repeat('0', 64));
        static::assertResponseStatusCodeSame(404);

        // For applications
        $status = Present::status($note, null);
        static::assertSame(['Main_Inkbrush_2D'], array_column($status['emojis'], 'shortcode'));
        static::assertStringStartsWith('http', $status['emojis'][0]['url']);
        static::assertSame(['kid'], array_column($status['account']['emojis'], 'shortcode'));

        // Once we have it, only get it again if it changes
        $this->mock();
        $this->requested = [];
        Model\Note::update($note, Model::jsonToType([...$json, 'tag' => [self::tag('Main_Inkbrush_2D', 'https://media.test/ink.png', '2020-01-01T00:00:00Z')]]));
        static::assertSame([], $this->requested);
        $old = CustomEmoji::path($ink->getFilename());
        Model\Note::update($note, Model::jsonToType([...$json, 'tag' => self::tag('Main_Inkbrush_2D', 'https://media.test/kid.gif')]));
        static::assertSame('image/gif', self::emoji('emoji1.test', 'Main_Inkbrush_2D')->getMimetype());
        static::assertFileDoesNotExist($old);

        // Others have their own
        $other = Explorer::getOneFromUri($this->person('emoji2.test', ['name' => ':kid:']));
        static::assertSame(':kid:', Emojis::render(':kid:', $other));
    }

    public function testLocal()
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = fn (string $nickname) => DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
        $file = function (string $name, string $content): UploadedFile {
            file_put_contents($path = tempnam(sys_get_temp_dir(), 'emoji'), $content);
            return new UploadedFile($path, $name, test: true);
        };
        $upload = function (array $files, string $shortcode = '', string $category = '') use ($client) {
            $form                 = $client->request('GET', '/admin/emojis')->selectButton('Add')->form();
            $values               = $form->getPhpValues();
            $values['add_emojis'] = [...$values['add_emojis'], 'shortcode' => $shortcode, 'category' => $category];
            $client->request('POST', $form->getUri(), $values, ['add_emojis' => ['images' => $files]]);
        };

        $client->loginUser($user('taken_user'));
        $client->request('GET', '/admin/emojis');
        static::assertResponseStatusCodeSame(403);
        $client->request('GET', '/feed/home');
        static::assertSelectorExists('.emoji-picker[data-emojis]');
        static::assertSelectorNotExists('.emoji-picker button[data-emoji]');

        $client->loginUser($user('admin'));
        $upload([$file('blobcat.png', base64_decode(self::PNG)), $file('party.gif', base64_decode(self::GIF))], category: 'Cats');
        static::assertResponseRedirects();
        static::assertSame('Cats', self::emoji(CustomEmoji::LOCAL, 'blobcat')->getCategory());
        $upload([$file('x.png', base64_decode(self::PNG))], 'not valid');
        static::assertSelectorTextContains('main', "can't be used as a name");
        $upload([$file('text.png', 'hello')]);
        static::assertSelectorTextContains('main', "isn't an image");
        static::assertNull(self::emoji(CustomEmoji::LOCAL, 'text'));

        // Choosing it
        $client->loginUser($user('taken_user'));
        $client->request('GET', '/feed/home');
        static::assertSelectorCount(2, '.emoji-picker button[data-emoji]');
        $client->request('GET', '/api/v1/custom_emojis');
        static::assertSame(['blobcat', 'party'], array_column(json_decode($client->getResponse()->getContent(), true), 'shortcode'));

        // Using it
        [, $note] = Posting::storeLocalNote(actor: $user('taken_user')->getActor(), content: 'hi :blobcat: :party', content_type: 'text/plain', locale: 'en', scope: VisibilityScope::EVERYWHERE);
        static::assertStringContainsString('alt=":blobcat:"', Emojis::render($note->getRendered(), $note));
        $type = Model\Note::toType(DB::findOneBy(Note::class, ['id' => $note->getId()]))->toArray();
        $tags = array_values(array_filter($type['tag'], fn (array $tag) => $tag['type'] === 'Emoji'));
        static::assertCount(1, $tags);
        static::assertSame([':blobcat:', 'image/png'], [$tags[0]['name'], $tags[0]['icon']['mediaType']]);
        static::assertStringStartsWith('http', $tags[0]['icon']['url']);
        static::assertContains(['Emoji' => 'toot:Emoji'], $type['@context']);

        $actor = $user('taken_user')->getActor();
        $actor->setFullname('Me :party:');
        $json = json_decode(Model\Actor::toJson($actor), true);
        static::assertSame([':party:'], array_column($json['tag'], 'name'));

        // Removing it
        $client->loginUser($user('admin'));
        $form   = $client->request('GET', '/admin/emojis')->selectButton('Remove the selected ones')->form();
        $values = $form->getPhpValues();
        $client->request('POST', $form->getUri(), ['remove_emojis' => [...$values['remove_emojis'], 'selected' => ['blobcat', 'party']]]);
        static::assertResponseRedirects();
        static::assertSame(0, DB::count(CustomEmoji::class, ['host' => CustomEmoji::LOCAL]));
        static::assertSame('hi :blobcat:', Emojis::render('hi :blobcat:', $actor));
    }

    public function testUnsupported()
    {
        static::expectException(RuntimeException::class);
        CustomEmoji::store(CustomEmoji::LOCAL, 'text', 'hello');
    }
}
