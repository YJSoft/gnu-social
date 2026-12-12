<?php

declare(strict_types = 1);

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\DB;
use App\Core\Event;
use App\Core\HTTPClient;
use App\Core\Queue;
use App\Entity\Actor;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Component\Notification\Entity\Notification;
use Component\Subscription\Entity\ActorSubscription;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Plugin\ActivityPub\Util\Model;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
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
        $group    = DB::findOneBy('local_group', ['nickname' => 'taken_public_group'])->getActorId();
        $make     = fn (int $id) => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => "https://instance.gnusocial.test/follows/{$id}",
            'type'     => 'Follow',
            'actor'    => self::FOLLOWER,
            'object'   => $followed->getUri(),
        ];

        // The signature includes the path, which isn't the same for each inbox
        foreach (['/inbox.json', "/actor/{$followed->getId()}/inbox.json", "/actor/{$group}/inbox.json"] as $path) {
            static::assertSame(202, self::post($client, $path, $make(1), $private), $path . " " . $client->getResponse()->getContent());
        }
        static::assertSame(404, self::post($client, '/actor/9999999/inbox.json', $make(1), $private));

        $bus = new class implements MessageBusInterface {
            public array $messages = [];
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;
                return new Envelope($message);
            }
        };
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
