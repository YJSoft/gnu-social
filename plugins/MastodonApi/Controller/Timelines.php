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

use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Note;
use App\Util\Common;
use Component\Attachment\Entity\AttachmentToNote;
use Component\Collection\Collection;
use Component\Subscription\Entity\ActorSubscription;
use Component\Tag\Entity\NoteTag;
use Component\Tag\Tag;
use Doctrine\ORM\QueryBuilder;
use Plugin\ActivityPub\ActivityPub;
use Plugin\Favourite\Entity\NoteFavourite;
use Plugin\MastodonApi\Util\ApiException;
use Plugin\MastodonApi\Util\Present;
use Plugin\RepeatNote\Entity\NoteRepeat;

/**
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Timelines
{
    private static function show(Api $api, QueryBuilder $qb): array
    {
        if ($api->flag('only_media')) {
            $qb->andWhere('note.id IN (SELECT media.note_id FROM ' . AttachmentToNote::class . ' media)');
        }
        return Present::statuses($api->page($qb, 'note'), $api->actor(), $api->getRequest());
    }

    public static function home(Api $api): array
    {
        $qb = Collection::noteQueryBuilder($api->actor());
        $qb->andWhere('note.actor_id = :me OR note.actor_id IN (SELECT s.subscribed_id FROM ' . ActorSubscription::class . ' s WHERE s.subscriber_id = :me)')
            ->setParameter('me', $api->actor()->getId());
        return self::show($api, $qb);
    }

    private static function everyone(Api $api): QueryBuilder
    {
        $qb = Collection::noteQueryBuilder($api->actor());
        $qb->andWhere('note.scope IN (:public)')->setParameter('public', [VisibilityScope::EVERYWHERE->value, VisibilityScope::LOCAL->value])
            ->andWhere('note.id NOT IN (SELECT repeated.note_id FROM ' . NoteRepeat::class . ' repeated)');
        if ($api->flag('local') || $api->flag('remote')) {
            $qb->andWhere('note.is_local = :local')->setParameter('local', $api->flag('local'));
        }
        return $qb;
    }

    public static function public(Api $api): array
    {
        if (\is_null($api->actor()) && !$api->flag('local')) {
            // As in the site itself
            throw new ApiException('This method requires an authenticated user', 422);
        }
        return self::show($api, self::everyone($api));
    }

    public static function tag(Api $api): array
    {
        $tag = Tag::extract($api->text('tag') ?? '');
        $qb  = self::everyone($api)
            ->andWhere('note.id IN (SELECT t.note_id FROM ' . NoteTag::class . ' t WHERE t.tag = :tag OR t.canonical = :canonical)')
            ->setParameter('tag', $tag)
            ->setParameter('canonical', Tag::canonicalTag($tag));
        return self::show($api, $qb);
    }

    public static function favourites(Api $api): array
    {
        $qb = Collection::noteQueryBuilder($api->actor());
        $qb->andWhere('note.id IN (SELECT f.note_id FROM ' . NoteFavourite::class . ' f WHERE f.actor_id = :me)')->setParameter('me', $api->actor()->getId());
        return self::show($api, $qb);
    }

    public static function search(Api $api): array
    {
        $query  = trim($api->text('q') ?? '');
        $type   = $api->text('type');
        $result = ['accounts' => [], 'statuses' => [], 'hashtags' => []];
        if ($query === '') {
            return $result;
        }
        if (Common::isValidHttpUrl($query)) {
            $found = $api->flag('resolve') ? ActivityPub::freeNetworkGrabRemote($query, on_behalf_of: $api->actor()) : ActivityPub::findKnown($query);
            if ($found instanceof Note) {
                $result['statuses'] = $found->isVisibleTo($api->actor()) ? [Present::status($found, $api->actor())] : [];
            } elseif ($found instanceof \App\Entity\Actor) {
                $result['accounts'] = [Present::account($found)];
            }
            return $result;
        }
        if (\in_array($type, [null, 'accounts'])) {
            $result['accounts'] = array_map(Present::account(...), Accounts::find($api, $query, $api->flag('resolve')));
        }
        if (\in_array($type, [null, 'hashtags'])) {
            $tag = ltrim($query, '#');
            if (Tag::validate($tag)) {
                $result['hashtags'] = [['name' => $tag, 'url' => rtrim(Router::url('root', type: Router::ABSOLUTE_URL), '/') . '/note-tag/' . rawurlencode($tag), 'history' => [], 'following' => false]];
            }
        }
        if (\in_array($type, [null, 'statuses']) && !str_starts_with($query, '#') && !str_starts_with($query, '@')) {
            $qb = Collection::noteQueryBuilder($api->actor());
            $qb->andWhere('LOWER(note.content) LIKE :text')->setParameter('text', '%' . addcslashes(mb_strtolower($query), '%_\\') . '%');
            $result['statuses'] = self::show($api, $qb);
        }
        return $result;
    }
}
