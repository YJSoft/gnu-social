<?php

declare(strict_types = 1);

namespace Plugin\Streaming\tests;

use App\Core\DB;
use App\Core\Event;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;
use Component\Subscription\Entity\ActorSubscription;
use Plugin\Favourite\Favourite;
use Plugin\MastodonApi\Util\Id;
use Plugin\OAuth2\Entity\Client;
use Plugin\Streaming\Streaming;
use Plugin\Streaming\Util\Connection;
use Plugin\Streaming\Util\Hub;
use Plugin\Streaming\Util\Publisher;
use Plugin\Streaming\Util\Ticket;
use ReflectionProperty;

class StreamingTest extends GNUsocialTestCase
{
    private const WEBSOCKET = "Upgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n";

    private Hub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        static::bootKernel();
        $this->hub = new Hub();
        self::pending();
    }

    private static function user(string $nickname): LocalUser
    {
        return DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
    }

    private static function token(string $nickname, string $scopes = 'read'): string
    {
        $token = Client::register(['client_name' => 'Test', 'redirect_uris' => 'urn:ietf:wg:oauth:2.0:oob', 'scopes' => $scopes], self::user($nickname)->getId())->createOwnToken();
        DB::flush();
        return $token->getId();
    }

    /**
     * What would've been sent to the command
     */
    private static function pending(): array
    {
        $property = new ReflectionProperty(Publisher::class, 'pending');
        $pending  = array_values($property->getValue());
        $property->setValue(null, []);
        return $pending;
    }

    /**
     * @return array{Connection, resource, string} with the headers of the answer
     */
    private function connect(string $path, string $headers = ''): array
    {
        [$ours, $theirs] = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        stream_set_blocking($theirs, false);
        $connection = new Connection($ours);
        fwrite($theirs, "GET /api/v1/streaming{$path} HTTP/1.1\r\nHost: localhost\r\n{$headers}\r\n");
        foreach ($connection->read() as [$target, $received]) {
            $this->hub->connect($connection, $target, $received);
        }
        return [$connection, $theirs, (string) fread($theirs, 65536)];
    }

    private function say(Connection $connection, mixed $socket, array $message): void
    {
        $json = json_encode($message, \JSON_THROW_ON_ERROR);
        $mask = 'abcd';
        fwrite($socket, \chr(0x81) . \chr(0x80 | \strlen($json)) . $mask . ($json ^ str_pad('', \strlen($json), $mask)));
        foreach ($connection->read() as $received) {
            static::assertSame($json, $received);
            $this->hub->receive($connection, $received);
        }
    }

    /**
     * @return array<array<string, mixed>> messages in the frames that are pending
     */
    private static function messages(mixed $socket): array
    {
        $data   = (string) stream_get_contents($socket);
        $result = [];
        while ($data !== '') {
            $length = \ord($data[1]);
            $start  = 2;
            if ($length === 126) {
                [$length, $start] = [unpack('n', $data, 2)[1], 4];
            }
            $result[] = json_decode(substr($data, $start, $length), true);
            $data     = substr($data, $start + $length);
        }
        return $result;
    }

    public function testConnections()
    {
        static::assertStringEndsWith('OK', $this->connect('/health')[2]);
        static::assertStringStartsWith('HTTP/1.1 401', $this->connect('/user')[2]);
        static::assertStringStartsWith('HTTP/1.1 401', $this->connect('?stream=user&access_token=wrong', self::WEBSOCKET)[2]);
        static::assertStringStartsWith('HTTP/1.1 401', $this->connect('/page?ticket=1.9999999999.' . str_repeat('0', 64), self::WEBSOCKET)[2]);
        static::assertNull(Ticket::check('1' . Ticket::create(1)));
        static::assertSame(0, Ticket::check(Ticket::create(null)));

        $token = self::token('taken_user', 'read:statuses');
        static::assertStringStartsWith('HTTP/1.1 400', $this->connect('/nothing', "Authorization: Bearer {$token}\r\n")[2]);
        static::assertStringStartsWith('HTTP/1.1 401', $this->connect('/user/notification', "Authorization: Bearer {$token}\r\n")[2]);
        static::assertStringContainsString('text/event-stream', $this->connect('/public/local', "Authorization: Bearer {$token}\r\n")[2]);
        // The example in RFC 6455
        $answer = $this->connect('', self::WEBSOCKET . "Sec-WebSocket-Protocol: {$token}\r\n")[2];
        static::assertStringStartsWith('HTTP/1.1 101', $answer);
        static::assertStringContainsString('Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $answer);
        static::assertStringContainsString("Sec-WebSocket-Protocol: {$token}", $answer);
    }

    public function testApplications()
    {
        $author    = self::user('taken_user')->getActor();
        $other     = self::user('form_personal_info_test_user')->getActor();
        $token     = self::token('form_personal_info_test_user');
        [$ws, $to] = $this->connect("?access_token={$token}", self::WEBSOCKET);
        $this->say($ws, $to, ['type' => 'subscribe', 'stream' => 'user']);
        $this->say($ws, $to, ['type' => 'subscribe', 'stream' => 'hashtag', 'tag' => 'Live']);
        $this->say($ws, $to, ['type' => 'subscribe', 'stream' => 'wrong']);
        static::assertSame(400, self::messages($to)[0]['status']);
        [$sse, $sse_to] = $this->connect('/public/local', "Authorization: Bearer {$token}\r\n");
        $all            = [$ws, $sse];
        $tell           = function () use ($all): void {
            foreach (self::pending() as $message) {
                $this->hub->handle($message, $all);
            }
        };

        // They aren't subscribed, so it's only there for its tag
        [, $note] = Posting::storeLocalNote($author, 'now #live', 'text/plain', scope: VisibilityScope::LOCAL);
        $tell();
        $received = self::messages($to);
        static::assertCount(1, $received);
        static::assertSame([['hashtag', 'Live'], 'update'], [$received[0]['stream'], $received[0]['event']]);
        static::assertSame(Id::of($note), json_decode($received[0]['payload'], true)['id']);
        static::assertMatchesRegularExpression('/^event: update\ndata: \{.*\}\n\n$/D', (string) stream_get_contents($sse_to));

        // What's not for them isn't sent
        Posting::storeLocalNote($author, 'secret #live', 'text/plain', scope: VisibilityScope::ADDRESSEE);
        $tell();
        static::assertSame([], self::messages($to));
        static::assertSame('', (string) stream_get_contents($sse_to));

        DB::persist(ActorSubscription::create(['subscriber_id' => $other->getId(), 'subscribed_id' => $author->getId()]));
        DB::flush();
        Posting::storeLocalNote($author, 'for @form_personal_info_test_user', 'text/plain', scope: VisibilityScope::LOCAL);
        $tell();
        $events = array_column(self::messages($to), 'event');
        sort($events);
        static::assertSame(['notification', 'update'], $events);

        $this->say($ws, $to, ['type' => 'unsubscribe', 'stream' => 'hashtag', 'tag' => 'Live']);
        $id = Id::of($note);
        $note->delete($author);
        DB::flush();
        $tell();
        static::assertSame([['user'], 'delete', $id], array_values(self::messages($to)[0]));
        DB::removeBy(ActorSubscription::class, ['subscriber_id' => $other->getId(), 'subscribed_id' => $author->getId()]);
        DB::flush();
    }

    public function testPages()
    {
        $user               = self::user('taken_user');
        $other              = self::user('form_personal_info_test_user');
        [$page, $to]        = $this->connect('/page?ticket=' . Ticket::create($user->getId()), self::WEBSOCKET);
        [$guest, $guest_to] = $this->connect('/page?ticket=' . Ticket::create(null), self::WEBSOCKET);
        $tell               = function () use ($page, $guest): void {
            foreach (self::pending() as $message) {
                $this->hub->handle($message, [$page, $guest]);
            }
        };
        Event::handle('NotificationsSeen', [$user->getId()]);
        $tell();
        self::messages($to);
        static::assertSame(0, Streaming::countUnseen($user));

        [, $note] = Posting::storeLocalNote($user->getActor(), 'mine', 'text/plain', scope: VisibilityScope::LOCAL);
        $tell();
        $for_me = self::messages($to)[0];
        static::assertSame(['note', $note->getUuid(), true, true], [$for_me['event'], $for_me['payload']['id'], $for_me['payload']['local'], $for_me['payload']['home']]);
        static::assertFalse(self::messages($guest_to)[0]['payload']['home']);

        $activity = Favourite::favourNote($note->getId(), $other->getId());
        DB::flush();
        Event::handle('NewNotification', [Actor::getById($other->getId()), $activity, $activity->getAttentionTargets(), null]);
        $tell();
        static::assertSame([['event' => 'notification', 'payload' => ['unseen' => 1]]], self::messages($to));
        static::assertSame([], self::messages($guest_to));

        Event::handle('NotificationsSeen', [$user->getId()]);
        $tell();
        static::assertSame([['event' => 'seen', 'payload' => ['unseen' => 0]]], self::messages($to));
        static::assertSame(0, Streaming::countUnseen($user));
    }
}
