<?php

declare(strict_types = 1);

namespace App\Tests\Controller;

use App\Core\DB;
use App\Core\HTTPClient;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Component\Avatar\Entity\Avatar;
use Component\Tag\Entity\NoteTagBlock;
use Plugin\Cover\Entity\Cover;
use Plugin\Oomox\Entity\Oomox;
use Plugin\Pinboard\Entity\Token;
use Component\Posting\Posting;
use Plugin\WebHooks\Entity\WebHook;
use Plugin\WebHooks\WebHooks;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class SettingsFormsTest extends GNUsocialTestCase
{
    private KernelBrowser $client;
    private LocalUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->user = DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']);
        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($this->client, $this->user); // PHPUnit keeps the instances until the end
    }

    private function press(string $button, array $values = [], int $status = 200): void
    {
        $url     = "/person/{$this->user->getActor()->getPublicId()}/settings";
        $crawler = $this->client->request('GET', $url);
        static::assertResponseIsSuccessful();
        $form = $crawler->filter("button[name$='{$button}']")->form($values);
        $form[$form->getName() . '[_next]'] = $url; // The request it's taken from can be one of another test
        $this->client->submit($form);
        if ($this->client->getResponse()->isRedirect()) {
            $this->client->followRedirect();
        }
        static::assertResponseStatusCodeSame($status, $button);
        DB::clear();
    }

    private function find(string $class, string $key = 'actor_id'): array
    {
        return DB::findBy($class, [$key => $this->user->getId()]);
    }

    private static function image(int $red): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gs') . '.png';
        $img  = imagecreatetruecolor(300, 200);
        imagefill($img, 0, 0, imagecolorallocate($img, $red, 0, 0));
        imagepng($img, $path);
        return $path;
    }

    public function testImages()
    {
        $text = tempnam(sys_get_temp_dir(), 'gs');
        file_put_contents($text, 'not an image');

        foreach ([['save_avatar[save_avatar]', 'save_avatar[avatar]', Avatar::class], ['save_cover[save_cover]', 'save_cover[cover]', Cover::class]] as [$button, $field, $class]) {
            $this->press($button);
            $this->press($button, [$field => $text]);
            static::assertCount(0, $this->find($class));
            $this->press($button, [$field => self::image(10)]);
            $first = $this->find($class)[0]->getAttachmentId();
            $this->press($button, [$field => self::image(20)]);
            static::assertCount(1, $this->find($class));
            static::assertNotSame($first, $this->find($class)[0]->getAttachmentId());
        }

        $src = $this->client->request('GET', '/@some_user')->filter('.profile-main .cover-img')->attr('src');
        $this->client->request('GET', $src);
        static::assertResponseIsSuccessful();
        static::assertResponseHeaderSame('content-type', 'image/png');

        $this->press('remove_cover[remove_cover]');
        static::assertCount(0, $this->find(Cover::class));
        $this->client->request('GET', '/@some_user/cover');
        static::assertResponseStatusCodeSame(404);
    }

    public function testTags()
    {
        $this->press('new-tags-add[new-tags-add]', ['new-tags-add[new-tags]' => 'one, two']);
        $this->press('[one:remove]');
        $tags = array_map(fn ($t) => $t->getTag(), $this->user->getActor()->getSelfTags());
        static::assertContains('two', $tags);
        static::assertNotContains('one', $tags);

        // Both are the same when canonicalised
        $this->press('add[add]', ['add[tag]' => '#blocked']);
        $this->press('add[add]', ['add[tag]' => '#blocking']);
        static::assertSame(['blocking'], array_map(fn ($b) => $b->getTag(), $this->find(NoteTagBlock::class, 'blocker')));
    }

    public function testColours()
    {
        $this->press('save_oomox_colours_light[save_oomox_colours_light]', ['save_oomox_colours_light[colour_accent_light]' => '#111111']);
        $this->press('save_oomox_colours_dark[save_oomox_colours_dark]', ['save_oomox_colours_dark[colour_accent_dark]' => '#222222']);
        $this->press('save_oomox_colours_light[save_oomox_colours_light]', ['save_oomox_colours_light[colour_accent_light]' => '#333333']);
        $oomox = $this->find(Oomox::class)[0];
        static::assertSame(['#333333', '#222222'], [$oomox->getColourAccentLight(), $oomox->getColourAccentDark()]);
        $this->press('save_oomox_colours_light[colour_reset_light]');
        $oomox = $this->find(Oomox::class)[0];
        static::assertSame([null, '#222222'], [$oomox->getColourAccentLight(), $oomox->getColourAccentDark()]);
    }

    public function testNewNotes()
    {
        static::assertTrue($this->user->getIsFeedLive());
        $this->press('save_timeline[save_timeline]', ['save_timeline[is_feed_live]' => '0']);
        static::assertFalse(DB::findOneBy(LocalUser::class, ['id' => $this->user->getId()])->getIsFeedLive());
        $this->press('save_timeline[save_timeline]', ['save_timeline[is_feed_live]' => '1']);
        static::assertTrue(DB::findOneBy(LocalUser::class, ['id' => $this->user->getId()])->getIsFeedLive());
    }

    public function testPinboard()
    {
        $this->press('regenerate[enable]');
        $first = $this->find(Token::class)[0];
        static::assertTrue($first->getEnabled());
        $this->press('regenerate[regenerate]');
        static::assertNotSame($first->getToken(), $this->find(Token::class)[0]->getToken());
        $this->press('regenerate[enable]');
        static::assertFalse($this->find(Token::class)[0]->getEnabled());
    }

    public function testWebHookDelivery()
    {
        $requests = [];
        HTTPClient::setClient(new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, json_decode($options['body'], true)];
            return new MockResponse('');
        }));
        $actor                = $this->user->getActor();
        [$activity]           = Posting::storeLocalNote($actor, 'hook', 'text/plain', locale: 'en');
        $hooks                = new WebHooks();
        $enqueued             = [
            ['notifications', ['sender' => $actor, 'activity' => $activity, 'effective_targets' => [$actor], 'reason' => 'a reason']],
            ['subscriptions', ['subscriber' => $actor, 'activity' => $activity, 'target' => $actor, 'reason' => 'a reason']],
        ];
        foreach ($enqueued as [$type, $args]) {
            $hooks->onQueueWebhook($type, 'https://example.org/hook', $actor, $args);
        }
        static::assertSame(['notification', 'subscription'], array_map(fn ($r) => $r[2]['type'], $requests));
        foreach ($requests as [$method, $url, $body]) {
            static::assertSame(['POST', 'https://example.org/hook', 'a reason'], [$method, $url, $body['reason']]);
            static::assertSame('some_user', $body['targets'][0]['nickname']);
            static::assertSame('Create', $body['activity']['type']);
        }
    }

    public function testWebHooks()
    {
        $get = fn () => array_map(fn ($h) => [$h->getEvent(), $h->getTarget()], $this->find(WebHook::class));
        $this->press('save_webhooks[save_webhooks]', ['save_webhooks[notifications]' => 'https://example.org/hook']);
        static::assertSame([['notifications', 'https://example.org/hook']], $get());
        $this->press('save_webhooks[save_webhooks]', ['save_webhooks[notifications]' => 'http://example.org/hook'], status: 400);
        static::assertSame([['notifications', 'https://example.org/hook']], $get());
        $this->press('save_webhooks[save_webhooks]', ['save_webhooks[notifications]' => '']);
        static::assertSame([], $get());
    }
}
