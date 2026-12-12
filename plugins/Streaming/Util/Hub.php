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

namespace Plugin\Streaming\Util;

use App\Core\DB;
use App\Core\Event;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use Component\Subscription\Entity\ActorSubscription;
use Component\Tag\Entity\NoteTag;
use Component\Tag\Tag;
use Plugin\MastodonApi\Controller\Notifications;
use Plugin\MastodonApi\Util\Present;
use Plugin\OAuth2\OAuth2;
use Plugin\OAuth2\Util\Scopes;
use Plugin\RepeatNote\Entity\NoteRepeat;
use Plugin\Streaming\Streaming;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides what each of those connected gets
 *
 * @see https://docs.joinmastodon.org/methods/streaming/
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[Exclude]
class Hub
{
    private const PATH = '/api/v1/streaming';

    /**
     * Stream, to the scope that's needed
     */
    private const STREAMS = [
        'user'                => 'read:statuses',
        'user:notification'   => 'read:notifications',
        'public'              => 'read:statuses',
        'public:local'        => 'read:statuses',
        'public:remote'       => 'read:statuses',
        'public:media'        => 'read:statuses',
        'public:local:media'  => 'read:statuses',
        'public:remote:media' => 'read:statuses',
        'hashtag'             => 'read:statuses',
        'hashtag:local'       => 'read:statuses',
        // There's never anything in these
        'list'   => 'read:lists',
        'direct' => 'read:statuses',
    ];

    private const MAX_STREAMS = 50;

    /**
     * Of what's received from others later than that, as when they get a conversation that already existed, only the pages are told
     */
    private const RECENT = 6 * 3600;

    /**
     * Seconds until checking again that the token is still valid
     */
    private const RECHECK = 120;

    private static function request(): Request
    {
        $request = Request::create(self::PATH);
        $request->attributes->set('_route', 'streaming');
        return $request;
    }

    // Connections

    /**
     * @param array<string, string> $headers
     */
    public function connect(Connection $connection, string $target, array $headers): void
    {
        $path = rtrim(parse_url($target, \PHP_URL_PATH) ?: '', '/');
        parse_str(parse_url($target, \PHP_URL_QUERY) ?: '', $query);
        $text = fn (string $name): string => \is_string($query[$name] ?? null) ? $query[$name] : '';

        if ($path === self::PATH . '/health') {
            $connection->refuse(200, 'OK', 'text/plain');
            return;
        }

        // One of our own pages
        if ($path === self::PATH . '/page') {
            $actor_id = Ticket::check($text('ticket'));
            if (\is_null($actor_id)) {
                $connection->refuse(401, 'The ticket is invalid');
                return;
            }
            if (mb_strtolower($headers['upgrade'] ?? '') !== 'websocket') {
                $connection->refuse(400, 'This is only for WebSockets');
                return;
            }
            $connection->is_page       = true;
            $connection->actor         = $actor_id === 0 ? null : DB::findOneBy(Actor::class, ['id' => $actor_id], return_null: true);
            $connection->authenticated = $connection->accept($headers);
            return;
        }

        $token = match (true) {
            preg_match('/^Bearer\s+(\S+)$/Di', $headers['authorization'] ?? '', $matches) === 1 => $matches[1],
            $text('access_token') !== ''                                                        => $text('access_token'),
            default                                                                             => trim(explode(',', $headers['sec-websocket-protocol'] ?? '')[0]),
        };
        $connection->token = $token;
        if (!$this->authenticate($connection)) {
            $connection->refuse(401, 'The access token is invalid');
            return;
        }

        $is_websocket = mb_strtolower($headers['upgrade'] ?? '') === 'websocket';
        $stream       = $is_websocket || $text('stream') !== '' ? $text('stream') : str_replace('/', ':', mb_substr($path, mb_strlen(self::PATH) + 1));
        if ($text('only_media') !== '' && filter_var($text('only_media'), \FILTER_VALIDATE_BOOL) && str_starts_with($stream, 'public') && !str_ends_with($stream, ':media')) {
            $stream .= ':media';
        }
        if ($stream !== '' || !$is_websocket) {
            $error = $this->subscribe($connection, $stream, $text('tag'));
            if (!\is_null($error)) {
                $connection->refuse($error[1], $error[0]);
                return;
            }
        }
        $connection->accept($headers);
    }

    private function authenticate(Connection $connection): bool
    {
        $request = self::request();
        /** @var ?LocalUser $user */
        $user = null;
        if ($connection->token !== '') {
            Event::handle('AuthenticateToken', [$connection->token, $request, &$user]);
        }
        $connection->last_checked = time();
        if (!$user instanceof LocalUser) {
            return false;
        }
        $connection->actor         = $user->getActor();
        $connection->scopes        = Scopes::split($request->attributes->get(OAuth2::TOKEN_ATTRIBUTE)->getTokenScopes());
        $connection->authenticated = true;
        return true;
    }

    /**
     * @return null|array{string, int} what's wrong
     */
    private function subscribe(Connection $connection, string $stream, string $tag): ?array
    {
        if (!\array_key_exists($stream, self::STREAMS)) {
            return ['Unknown stream type', 400];
        }
        if (!Scopes::include($connection->scopes, self::STREAMS[$stream])) {
            return ['Access token does not have the required scopes', 401];
        }
        $has_tag = str_starts_with($stream, 'hashtag');
        if ($has_tag && ($tag === '' || mb_strlen($tag) > 100)) {
            return ['Missing tag name parameter', 400];
        }
        if (\count($connection->streams) >= self::MAX_STREAMS) {
            return ['Too many streams', 429];
        }
        $connection->streams[$has_tag ? "{$stream}#{$tag}" : $stream] = [$stream, $has_tag ? $tag : null];
        return null;
    }

    /**
     * What applications can ask for once they're connected
     */
    public function receive(Connection $connection, string $message): void
    {
        if ($connection->is_page) {
            return;
        }
        $args   = json_decode($message, true);
        $stream = \is_array($args) && \is_string($args['stream'] ?? null) ? $args['stream'] : null;
        $tag    = \is_array($args) && \is_string($args['tag'] ?? null) ? $args['tag'] : '';
        if (\is_null($stream) || !\in_array($args['type'] ?? null, ['subscribe', 'unsubscribe'])) {
            $connection->sendError('Invalid message', 400);
        } elseif ($args['type'] === 'unsubscribe') {
            unset($connection->streams[$tag === '' ? $stream : "{$stream}#{$tag}"]);
        } elseif (!\is_null($error = $this->subscribe($connection, $stream, $tag))) {
            $connection->sendError(...$error);
        }
    }

    /**
     * Whether they can still be connected
     */
    public function check(Connection $connection): bool
    {
        return \is_null($connection->token) || $connection->last_checked + self::RECHECK > time() || $this->authenticate($connection);
    }

    // Events

    /**
     * @param array<string, mixed> $message     see Publisher
     * @param Connection[]         $connections
     */
    public function handle(array $message, array $connections): void
    {
        $connections = array_filter($connections, fn (Connection $connection) => $connection->authenticated && $connection->isReady());
        if ($connections === []) {
            return;
        }
        match ($message['type'] ?? null) {
            'note'         => $this->note($message['id'], $connections, 'update'),
            'edit'         => $this->note($message['id'], $connections, 'status.update'),
            'delete'       => $this->delete($message['id'], $message['uuid'], $connections),
            'notification' => $this->notification($message['id'], $message['target'], $connections),
            'seen'         => $this->seen($message['target'], $connections),
            default        => null,
        };
    }

    /**
     * @param Connection[] $connections
     */
    private function note(int $id, array $connections, string $event): void
    {
        $note = DB::findOneBy(Note::class, ['id' => $id], return_null: true);
        if (\is_null($note)) {
            return; // It wasn't stored in the end, or it's already been deleted
        }
        $is_repeat  = DB::count(NoteRepeat::class, ['note_id' => $id]) > 0;
        $is_public  = \in_array($note->getScope(), [VisibilityScope::EVERYWHERE, VisibilityScope::LOCAL]);
        $is_recent  = $note->getIsLocal() || $note->getCreated()->getTimestamp() > time() - self::RECENT;
        $interested = [$note->getActorId() => true];
        foreach (DB::findBy(ActorSubscription::class, ['subscribed_id' => $note->getActorId()]) as $subscription) {
            $interested[$subscription->getSubscriberId()] = true;
        }
        $is_home = fn (Connection $connection): bool => isset($interested[$connection->actor?->getId() ?? 0]);

        // The names of the streams it's in, besides those of people
        $streams = [];
        if ($is_public && !$is_repeat) {
            $streams = ['public', $note->getIsLocal() ? 'public:local' : 'public:remote'];
            if ($note->getAttachments() !== []) {
                array_push($streams, ...array_map(fn (string $stream) => "{$stream}:media", $streams));
            }
        }
        $tags = [];
        foreach ($streams === [] ? [] : DB::findBy(NoteTag::class, ['note_id' => $id]) as $tag) {
            $tags[mb_strtolower($tag->getTag())]       = true;
            $tags[mb_strtolower($tag->getCanonical())] = true;
        }

        $statuses = [];
        $json     = function (?Actor $actor) use (&$statuses, $note): string {
            return $statuses[$actor?->getId() ?? 0] ??= json_encode(Present::statuses([$note], $actor, self::request())[0] ?? null, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        };
        foreach ($connections as $connection) {
            if ($connection->is_page) {
                // They get it from the page itself, as that's where it's known what's in it
                if (!$is_repeat && ($is_public || $note->isVisibleTo($connection->actor))) {
                    $connection->send([], $event === 'update' ? 'note' : 'edit', json_encode([
                        'id'           => $note->getUuid(),
                        'local'        => $note->getIsLocal(),
                        'home'         => $is_home($connection),
                        'conversation' => parse_url($note->getConversationUrl(), \PHP_URL_PATH),
                    ], \JSON_UNESCAPED_SLASHES));
                }
                continue;
            }
            foreach ($is_recent ? $connection->streams : [] as [$stream, $tag]) {
                $included = match ($stream) {
                    'user'          => $is_home($connection),
                    'hashtag'       => $this->hasTag($tags, $tag),
                    'hashtag:local' => $note->getIsLocal() && $this->hasTag($tags, $tag),
                    default         => \in_array($stream, $streams),
                };
                if ($included && ($status = $json($connection->actor)) !== 'null') {
                    $connection->send(\is_null($tag) ? [$stream] : [$stream, $tag], $event, $status);
                }
            }
        }
    }

    /**
     * @param array<string, true> $tags
     */
    private function hasTag(array $tags, string $tag): bool
    {
        return isset($tags[mb_strtolower($tag)]) || isset($tags[mb_strtolower(Tag::canonicalTag($tag))]);
    }

    /**
     * @param Connection[] $connections
     */
    private function delete(string $id, string $uuid, array $connections): void
    {
        foreach ($connections as $connection) {
            if ($connection->is_page) {
                $connection->send([], 'delete', json_encode(['id' => $uuid]));
                continue;
            }
            foreach ($connection->streams as [$stream, $tag]) {
                if (!\in_array($stream, ['user:notification', 'list', 'direct'])) {
                    $connection->send(\is_null($tag) ? [$stream] : [$stream, $tag], 'delete', $id);
                }
            }
        }
    }

    /**
     * @param Connection[] $connections
     *
     * @return Connection[]
     */
    private static function of(int $actor_id, array $connections): array
    {
        return array_filter($connections, fn (Connection $connection) => $connection->actor?->getId() === $actor_id);
    }

    /**
     * @param Connection[] $connections
     */
    private function notification(int $activity_id, int $target_id, array $connections): void
    {
        $connections = self::of($target_id, $connections);
        $target      = $connections === [] ? null : DB::findOneBy(Actor::class, ['id' => $target_id], return_null: true);
        $activity    = \is_null($target) ? null : DB::findOneBy(Activity::class, ['id' => $activity_id], return_null: true);
        if (\is_null($activity)) {
            return;
        }
        $concerns = Notifications::query($target, Notifications::TYPES)->andWhere('activity.id = :id')->setParameter('id', $activity_id)->getQuery()->getResult() !== [];
        $json     = $concerns ? json_encode(Notifications::present($activity, $target), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) : 'null';
        $unseen   = null;
        foreach ($connections as $connection) {
            if ($connection->is_page) {
                $unseen ??= Streaming::countUnseen(DB::findOneBy(LocalUser::class, ['id' => $target_id]));
                $connection->send([], 'notification', json_encode(['unseen' => $unseen]));
                continue;
            }
            foreach ($json === 'null' ? [] : $connection->streams as [$stream]) {
                if (($stream === 'user' && Scopes::include($connection->scopes, 'read:notifications')) || $stream === 'user:notification') {
                    $connection->send([$stream], 'notification', $json);
                }
            }
        }
    }

    /**
     * @param Connection[] $connections
     */
    private function seen(int $target_id, array $connections): void
    {
        foreach (self::of($target_id, $connections) as $connection) {
            if ($connection->is_page) {
                $connection->send([], 'seen', '{"unseen":0}');
            }
        }
    }
}
