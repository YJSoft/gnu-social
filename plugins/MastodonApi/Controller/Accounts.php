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

namespace Plugin\MastodonApi\Controller;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use Component\Attachment\Entity\AttachmentToNote;
use Component\Collection\Collection;
use Component\Subscription\Entity\ActorSubscription;
use Component\Subscription\Subscription;
use Plugin\ActivityPub\ActivityPub;
use Plugin\MastodonApi\Util\ApiException;
use Plugin\MastodonApi\Util\Id;
use Plugin\MastodonApi\Util\Present;
use Plugin\RepeatNote\Entity\NoteRepeat;

/**
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Accounts
{
    public static function verifyCredentials(Api $api): array
    {
        $actor = $api->actor();
        return [
            ...Present::account($actor),
            'source' => [
                'privacy'               => Common::config('site', 'private') ? 'unlisted' : 'public',
                'sensitive'             => false,
                'language'              => $actor->getTopLanguage()->getLocale(),
                'note'                  => $actor->getBio() ?? '',
                'fields'                => [],
                'follow_requests_count' => 0,
            ],
            'role' => ['id' => '-99', 'name' => '', 'permissions' => '0', 'color' => '', 'highlighted' => false],
        ];
    }

    public static function updateCredentials(Api $api): array
    {
        $id    = $api->actor()->getId();
        $actor = DB::findOneBy(Actor::class, ['id' => $id]); // It can come from the cache, and changes to that would be lost
        if ($api->has('display_name')) {
            $name = trim($api->text('display_name') ?? '');
            if (mb_strlen($name) > 64) {
                throw ApiException::invalid('Display name is too long (maximum is 64 characters)');
            }
            $actor->setFullname($name === '' ? null : $name);
        }
        if ($api->has('note')) {
            $actor->setBio($api->text('note'));
        }
        DB::persist($actor);
        DB::flush();
        foreach (['id', 'nickname', 'fullname'] as $key) {
            Cache::delete(Actor::cacheKeys($id)[$key]);
        }
        Event::handle('ActorFormInvalidateRelated', [$actor, null]);
        return self::verifyCredentials($api);
    }

    public static function show(Api $api): array
    {
        return Present::account($api->find(Actor::class));
    }

    /**
     * @param bool $resolve whether to ask other servers about those that we don't know
     */
    public static function byAddress(string $address, bool $resolve): ?Actor
    {
        $parts = explode('@', preg_replace('/^(?:acct:)?@?/', '', trim($address)));
        if ($parts[0] === '' || \count($parts) > 2) {
            return null;
        }
        if (\count($parts) === 1 || mb_strtolower($parts[1]) === mb_strtolower(Common::config('site', 'server'))) {
            return DB::findOneBy(Actor::class, ['nickname' => mb_strtolower($parts[0]), 'is_local' => true, 'type' => Actor::PERSON], return_null: true);
        }
        foreach (DB::findBy(Actor::class, ['nickname' => $parts[0], 'is_local' => false]) as $actor) {
            if (mb_strtolower(Present::acct($actor)) === mb_strtolower(implode('@', $parts))) {
                return $actor;
            }
        }
        $found = $resolve ? ActivityPub::freeNetworkGrabRemote(implode('@', $parts), on_behalf_of: Common::actor()) : null;
        return $found instanceof Actor ? $found : null;
    }

    public static function lookup(Api $api): array
    {
        return Present::account(self::byAddress($api->text('acct') ?? '', resolve: false) ?? throw ApiException::notFound());
    }

    /**
     * @return Actor[]
     */
    public static function find(Api $api, string $query, bool $resolve): array
    {
        $query = trim($query);
        $exact = str_contains($query, '@') ? self::byAddress($query, $resolve) : null;
        $text  = addcslashes(mb_strtolower(explode('@', ltrim($query, '@'))[0]), '%_\\');
        if ($text === '') {
            return [];
        }
        $qb = Api::queryBuilder()->select('actor')->from(Actor::class, 'actor')
            ->where('LOWER(actor.nickname) LIKE :text OR LOWER(actor.fullname) LIKE :text')
            ->andWhere('actor.type <> :bot OR actor.is_local = false') // Ours is the site itself
            ->setParameter('bot', Actor::BOT)
            ->setParameter('text', "%{$text}%")
            ->orderBy('actor.is_local', 'DESC')->addOrderBy('actor.id', 'ASC');
        if (str_contains(ltrim($query, '@'), '@')) {
            return \is_null($exact) ? [] : [$exact];
        }
        if ($api->flag('following')) {
            $qb->andWhere('actor.id IN (SELECT s.subscribed_id FROM ' . ActorSubscription::class . ' s WHERE s.subscriber_id = :me)')->setParameter('me', $api->actor()->getId());
        }
        return $api->pageByOffset($qb);
    }

    public static function search(Api $api): array
    {
        return array_map(Present::account(...), self::find($api, $api->text('q') ?? '', $api->flag('resolve')));
    }

    public static function relationships(Api $api): array
    {
        $result = [];
        foreach (\array_slice($api->texts('id'), 0, 80) as $id) {
            $other = ctype_digit($id) && \strlen($id) <= 19 ? Id::find(Actor::class, $id) : null;
            if (!\is_null($other)) {
                $result[] = Present::relationship($api->actor(), $other);
            }
        }
        return $result;
    }

    public static function statuses(Api $api): array
    {
        $actor = $api->find(Actor::class);
        if ($api->flag('pinned')) {
            return [];
        }
        $qb = Collection::noteQueryBuilder($api->actor())->andWhere('note.actor_id = :author')->setParameter('author', $actor->getId());
        if ($api->flag('exclude_replies')) {
            $qb->andWhere('note.reply_to IS NULL');
        }
        if ($api->flag('exclude_reblogs')) {
            $qb->andWhere('note.id NOT IN (SELECT r.note_id FROM ' . NoteRepeat::class . ' r)');
        }
        if ($api->flag('only_media')) {
            $qb->andWhere('note.id IN (SELECT m.note_id FROM ' . AttachmentToNote::class . ' m)');
        }
        return Present::statuses($api->page($qb, 'note'), $api->actor(), $api->getRequest());
    }

    private static function subscriptions(Api $api, string $of, string $other): array
    {
        $actor = $api->find(Actor::class);
        $qb    = Api::queryBuilder()->select('actor')->from(Actor::class, 'actor')
            ->join(ActorSubscription::class, 's', 'WITH', "s.{$other} = actor.id")
            ->where("s.{$of} = :id AND s.{$other} <> :id")->setParameter('id', $actor->getId())
            ->orderBy('s.created', 'DESC')->addOrderBy('actor.id', 'DESC');
        return array_map(Present::account(...), $api->pageByOffset($qb));
    }

    public static function followers(Api $api): array
    {
        return self::subscriptions($api, 'subscribed_id', 'subscriber_id');
    }

    public static function following(Api $api): array
    {
        return self::subscriptions($api, 'subscriber_id', 'subscribed_id');
    }

    public static function follow(Api $api): array
    {
        $actor = $api->actor();
        $other = $api->find(Actor::class);
        if ($actor->getId() === $other->getId() || $other->getType() === Actor::BOT && $other->getIsLocal()) {
            throw new ApiException('This action is not allowed', 403);
        }
        if (!\is_null(Subscription::subscribe($actor, $other, source: 'api'))) {
            DB::flush();
            Subscription::refreshSubscriptionCount($actor, $other);
        }
        return Present::relationship($actor, $other);
    }

    public static function unfollow(Api $api): array
    {
        $actor = $api->actor();
        $other = $api->find(Actor::class);
        if (!\is_null(Subscription::unsubscribe($actor, $other, source: 'api'))) {
            DB::flush();
            Subscription::refreshSubscriptionCount($actor, $other);
        }
        return Present::relationship($actor, $other);
    }
}
