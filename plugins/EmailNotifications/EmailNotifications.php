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
 * Handle email notifications
 *
 * @package  GNUsocial
 * @category Plugin
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\EmailNotifications;

use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Mailer;
use App\Core\Modules\Plugin;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use Component\Notification\Entity\UserNotificationPrefs;
use EventResult;

class EmailNotifications extends Plugin
{
    public function onAddNotificationTransport(array &$form_defs): EventResult
    {
        $form_defs['Email']   = $form_defs['placeholder'];
        $form_defs['Email'][] = $form_defs['placeholder']['save']('Email', 'save_email_notifications');
        unset($form_defs['Email']['post_on_status_change']);
        return Event::next;
    }

    /**
     * Runs on the queue. Email $target about $activity, if they want to
     */
    public function onDeliverNotificationLocal(Actor $sender, Activity $activity, Actor $target, ?string $reason): EventResult
    {
        if (!Mailer::isEnabled() || !$target->isPerson()) {
            return Event::next;
        }
        $user = LocalUser::getByPK($target->getId());
        if (\is_null($user) || !$user->getIsEmailVerified()) {
            return Event::next;
        }

        $note  = $activity->getObjectType() === Note::schemaName() ? DB::findOneBy(Note::class, ['id' => $activity->getObjectId()], return_null: true) : null;
        $prefs = UserNotificationPrefs::getByUserAndTransport($user->getId(), 'email') ?? UserNotificationPrefs::create(['user_id' => $user->getId(), 'transport' => 'email']);
        $who   = $activity->getActor()->getBestName();
        if ($activity->getVerb() === 'subscribe') {
            [$wanted, $subject] = [$prefs->getSubscription(), _m('{nickname} subscribed to you', ['{nickname}' => $who])];
        } elseif ($activity->getVerb() === 'favourite' && $note?->getActorId() === $target->getId()) {
            [$wanted, $subject] = [$prefs->getFavorite(), _m('{nickname} favourited your note', ['{nickname}' => $who])];
        } elseif ($activity->getVerb() === 'create' && !\is_null($note)) {
            if (!$note->isVisibleTo($target)) {
                return Event::next;
            }
            [$wanted, $subject] = match (true) {
                $note->getScope()                                                                   === VisibilityScope::MESSAGE => [$prefs->getDm(), _m('{nickname} sent you a message', ['{nickname}' => $who])],
                !\is_null($note->getReplyTo()) && Note::getById($note->getReplyTo())?->getActorId() === $target->getId()         => [$prefs->getReply(), _m('{nickname} replied to you', ['{nickname}' => $who])],
                \in_array($target->getId(), $note->getAttentionTargetIds())                                                      => [$prefs->getMention(), _m('{nickname} mentioned you', ['{nickname}' => $who])],
                default                                                                                                          => [$prefs->getActivityBySubscribed(), _m('{nickname} posted a note', ['{nickname}' => $who])],
            };
        } else {
            return Event::next;
        }

        if ($wanted) {
            Mailer::send($user, $subject, 'email_notifications/email.html.twig', ['subject' => $subject, 'actor' => $activity->getActor(), 'note' => $note]);
        }
        return Event::next;
    }
}
