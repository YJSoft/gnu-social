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
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\Note;
use Component\Notification\Entity\Attention;
use Component\Notification\Entity\Notification;
use Component\Subscription\Entity\ActorSubscription;
use Doctrine\ORM\QueryBuilder;
use Plugin\ActivityPub\Entity\ActivitypubQuote;
use Plugin\Favourite\Entity\NoteFavourite;
use Plugin\MastodonApi\Util\ApiException;
use Plugin\MastodonApi\Util\Id;
use Plugin\MastodonApi\Util\Present;
use Plugin\RepeatNote\Entity\NoteRepeat;

/**
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Notifications
{
    public const TYPES = ['follow', 'favourite', 'reblog', 'mention'];

    /**
     * In Mastodon these are only about what concerns you, unlike ours, which include what's done by those you're subscribed
     * to. Also leave out what was undone
     */
    public static function query(Actor $actor, array $types): QueryBuilder
    {
        $mine  = fn (string $alias) => "activity.object_id IN (SELECT {$alias}.id FROM " . Note::class . " {$alias} WHERE {$alias}.actor_id = :me)";
        $kinds = [
            'follow'    => "activity.verb = 'subscribe' AND activity.object_type = 'actor' AND activity.object_id = :me AND activity.actor_id IN (SELECT s.subscriber_id FROM " . ActorSubscription::class . ' s WHERE s.subscribed_id = :me)',
            'favourite' => "activity.verb = 'favourite' AND activity.object_type = 'note' AND {$mine('favoured')} AND EXISTS (SELECT f.note_id FROM " . NoteFavourite::class . ' f WHERE f.note_id = activity.object_id AND f.actor_id = activity.actor_id)',
            'reblog'    => "activity.verb = 'repeat' AND activity.object_type = 'note' AND {$mine('repeated')} AND EXISTS (SELECT r.note_id FROM " . NoteRepeat::class . ' r WHERE r.repeat_of = activity.object_id AND r.actor_id = activity.actor_id)',
            'mention'   => "activity.verb = 'create' AND activity.object_type = 'note' AND activity.object_id IN (SELECT a.object_id FROM " . Attention::class . " a WHERE a.object_type = 'note' AND a.target_id = :me) AND activity.object_id IN (SELECT e.id FROM " . Note::class . ' e)',
        ];
        $kinds = array_intersect_key($kinds, array_flip($types));
        return Api::queryBuilder()->select('activity')->from(Activity::class, 'activity')
            ->where('activity.actor_id <> :me AND activity.id IN (SELECT notification.activity_id FROM ' . Notification::class . ' notification WHERE notification.target_id = :me)')
            ->andWhere($kinds === [] ? '1 = 0' : '(' . implode(') OR (', $kinds) . ')')
            ->setParameter('me', $actor->getId());
    }

    public static function present(Activity $activity, Actor $actor): ?array
    {
        $type = ['subscribe' => 'follow', 'favourite' => 'favourite', 'repeat' => 'reblog', 'create' => 'mention'][$activity->getVerb()];
        $note = $type === 'follow' ? null : DB::findOneBy(Note::class, ['id' => $activity->getObjectId()], return_null: true);
        if ($type !== 'follow' && !$note?->isVisibleTo($actor)) {
            return null;
        }
        if ($type === 'mention' && ActivitypubQuote::getByNoteId($note->getId())?->getQuoted()?->getActorId() === $actor->getId()) {
            $type = 'quote';
        }
        return [
            'id'         => Id::of($activity),
            'type'       => $type,
            'group_key'  => 'ungrouped-' . Id::of($activity),
            'created_at' => $activity->getCreated()->format('Y-m-d\TH:i:s.000\Z'),
            'account'    => Present::account($activity->getActor()),
            ...(\is_null($note) ? [] : ['status' => Present::status($note, $actor)]),
        ];
    }

    public static function list(Api $api): array
    {
        $types = $api->texts('types') ?: self::TYPES;
        $types = array_diff($types, $api->texts('exclude_types'));
        $qb    = self::query($api->actor(), $types);
        if (!\is_null($api->text('account_id'))) {
            $qb->andWhere('activity.actor_id = :from')->setParameter('from', $api->find(Actor::class, 'account_id')->getId());
        }
        return array_values(array_filter(array_map(fn (Activity $activity) => self::present($activity, $api->actor()), $api->page($qb, 'activity'))));
    }

    private static function find(Api $api): Activity
    {
        $activity = $api->find(Activity::class);
        $known    = self::query($api->actor(), self::TYPES)->andWhere('activity.id = :id')->setParameter('id', $activity->getId())->getQuery()->getResult();
        return $known === [] ? throw ApiException::notFound() : $activity;
    }

    public static function show(Api $api): array
    {
        return self::present(self::find($api), $api->actor()) ?? throw ApiException::notFound();
    }

    public static function dismiss(Api $api): object
    {
        DB::removeBy(Notification::class, ['activity_id' => self::find($api)->getId(), 'target_id' => $api->actor()->getId()]);
        DB::flush();
        return (object) [];
    }

    public static function clear(Api $api): object
    {
        Api::queryBuilder()->delete(Notification::class, 'notification')->where('notification.target_id = :me')->setParameter('me', $api->actor()->getId())->getQuery()->execute();
        return (object) [];
    }

    /**
     * Up to where each timeline was read, to continue from another device
     */
    public static function markers(Api $api): object
    {
        $stored = Cache::get(self::markersKey($api->actor()), fn () => []);
        return (object) array_intersect_key($stored, array_flip($api->texts('timeline') ?: ['home', 'notifications']));
    }

    private static function markersKey(Actor $actor): string
    {
        return "mastodon-api-markers-{$actor->getId()}";
    }

    public static function saveMarkers(Api $api): object
    {
        $stored = Cache::get(self::markersKey($api->actor()), fn () => []);
        $saved  = [];
        foreach (['home', 'notifications'] as $timeline) {
            $id = $api->values($timeline)['last_read_id'] ?? null;
            if (\is_scalar($id) && ctype_digit((string) $id) && \strlen((string) $id) <= 19) {
                $saved[$timeline] = ['last_read_id' => (string) $id, 'version' => ($stored[$timeline]['version'] ?? 0) + 1, 'updated_at' => gmdate('Y-m-d\TH:i:s.000\Z')];
            }
        }
        Cache::set(self::markersKey($api->actor()), [...$stored, ...$saved]);
        return (object) $saved;
    }
}
