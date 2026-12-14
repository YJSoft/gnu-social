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

/**
 * Handle network public feed
 *
 * @package  GNUsocial
 * @category Controller
 *
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Component\Notification\Controller;

use App\Core\DB;
use App\Core\Event;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\Note;
use function App\Core\I18n\_m;
use App\Util\Common;
use Component\Collection\Collection as CollectionComponent;
use Component\Notification\Entity\Notification;
use Plugin\ActivityPub\Entity\ActivitypubQuote;
use Plugin\Favourite\Entity\NoteFavourite;
use Plugin\RepeatNote\Entity\NoteRepeat;
use Component\Collection\Util\Controller\FeedController;
use Symfony\Component\HttpFoundation\Request;

/**
 * @extends FeedController<\App\Entity\Note>
 */
class Feed extends FeedController
{
    /**
     * Everything with attention to current user
     *
     * @return ControllerResultType
     */
    public function notifications(Request $request): array
    {
        $user = Common::ensureLoggedIn();
        // Not when it's only to find out if there are any
        if (!$request->isXmlHttpRequest()) {
            Event::handle('NotificationsSeen', [$user->getId()]);
        }
        $groups = $this->notificationGroups($user->getActor(), $request);
        // These aren't about a note, so they'd be missing from the feed
        $new_subscriptions = ($this->int('page') ?? 1) > 1 ? [] : DB::dql(
            <<<'EOF'
                SELECT act FROM \App\Entity\Activity AS act
                    WHERE act.verb = 'subscribe' AND act.object_type = 'actor' AND act.object_id = :target_id
                        AND act.id IN (SELECT att.activity_id FROM \Component\Notification\Entity\Notification AS att WHERE att.target_id = :target_id)
                        AND act.actor_id IN (SELECT sub.subscriber_id FROM \Component\Subscription\Entity\ActorSubscription AS sub WHERE sub.subscribed_id = :target_id)
                        AND act.id IN (
                            SELECT MAX(last.id) FROM \App\Entity\Activity AS last
                                WHERE last.verb = 'subscribe' AND last.object_type = 'actor' AND last.object_id = :target_id
                                GROUP BY last.actor_id
                        )
                    ORDER BY act.id DESC
                EOF,
            ['target_id' => $user->getId()],
            ['limit' => 10],
        );
        return [
            '_template'         => 'notification/feed.html.twig',
            'page_title'        => _m('Notifications'),
            'should_format'     => true,
            'notes'               => [],
            'notification_groups' => $groups,
            'new_subscriptions'   => $new_subscriptions,
        ];
    }

    /**
     * The current page of what was done about notes, newest first, as each one would be told:
     * those of the same kind about the same note together, by everyone who did it, as in "A and
     * 5 others repeated your note"
     *
     * @return array<int, array{id: string, kind: string, note: Note, actors: Actor[], created: \DateTimeInterface, mine: bool}>
     */
    private function notificationGroups(Actor $me, Request $request): array
    {
        $qb = DB::createQueryBuilder()->select('activity')->from(Activity::class, 'activity')
            ->where('activity.id IN (SELECT notification.activity_id FROM ' . Notification::class . ' notification WHERE notification.target_id = :me)')
            ->andWhere('activity.actor_id <> :me')
            ->andWhere("activity.object_type = 'note'")
            ->andWhere('activity.object_id IN (SELECT existing.id FROM ' . Note::class . ' existing)')
            ->setParameter('me', $me->getId())
            ->orderBy('activity.id', 'DESC');
        // What was undone isn't news anymore
        $kinds = ["activity.verb = 'create'"];
        if (class_exists(NoteRepeat::class)) {
            $kinds[] = "activity.verb = 'repeat' AND EXISTS (SELECT r.note_id FROM " . NoteRepeat::class . ' r WHERE r.repeat_of = activity.object_id AND r.actor_id = activity.actor_id)';
        }
        if (class_exists(NoteFavourite::class)) {
            $kinds[] = "activity.verb = 'favourite' AND EXISTS (SELECT f.note_id FROM " . NoteFavourite::class . ' f WHERE f.note_id = activity.object_id AND f.actor_id = activity.actor_id)';
        }
        $qb->andWhere('(' . implode(') OR (', $kinds) . ')');

        $page                    = $this->getPage();
        [$activities, $has_more] = CollectionComponent::fetchPage($qb, $page);
        $this->pagination        = ['page' => $page, 'has_more' => $has_more];

        // The same filters as any other feed, so what's blocked or muted isn't here either
        $notes = [];
        foreach ($activities as $activity) {
            $notes[$activity->getObjectId()] ??= Note::getById($activity->getObjectId());
        }
        $notes = array_filter($notes, fn (Note $note) => $note->isVisibleTo($me));
        $kept  = array_values($notes);
        Event::handle('FilterNoteList', [$me, &$kept, $request]);
        $kept = array_flip(array_map(fn (Note $note) => $note->getId(), $kept));

        $groups = [];
        foreach ($activities as $activity) {
            $note_id = $activity->getObjectId();
            if (!\array_key_exists($note_id, $kept)) {
                continue;
            }
            $note = $notes[$note_id];
            $kind = $activity->getVerb();
            if ($kind === 'create') {
                $kind = match (true) {
                    class_exists(ActivitypubQuote::class) && ActivitypubQuote::getByNoteId($note_id)?->getQuoted()?->getActorId() === $me->getId() => 'quote',
                    $note->getReplyToNote()?->getActorId() === $me->getId()                                                                       => 'reply',
                    default                                                                                                                         => 'mention',
                };
                // Each of these is a note of its own
                $key = "{$kind}-{$activity->getId()}";
            } else {
                $key = "{$kind}-{$note_id}";
            }
            if (!\array_key_exists($key, $groups)) {
                $groups[$key] = [
                    // The newest one, so that it counts as new when someone else does the same
                    'id'      => "notification-{$activity->getId()}",
                    'kind'    => $kind,
                    'note'    => $note,
                    'actors'  => [],
                    'created' => $activity->getCreated(),
                    'mine'    => $note->getActorId() === $me->getId(),
                ];
            }
            $groups[$key]['actors'][$activity->getActorId()] ??= $activity->getActor();
        }
        return array_map(fn (array $group) => [...$group, 'actors' => array_values($group['actors'])], array_values($groups));
    }
}
