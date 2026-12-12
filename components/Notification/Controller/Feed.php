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

use function App\Core\I18n\_m;
use App\Core\DB;
use App\Core\Event;
use App\Util\Common;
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
        $notes = $this->queryNotes(
            <<<'EOF'
                note.id IN (
                    SELECT act.object_id FROM \App\Entity\Activity AS act
                        WHERE act.object_type = 'note' AND act.id IN
                            (SELECT att.activity_id FROM \Component\Notification\Entity\Notification AS att WHERE att.target_id = :target_id)
                    )
                EOF,
            ['target_id' => $user->getId()],
        );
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
            'notes'             => $notes,
            'new_subscriptions' => $new_subscriptions,
        ];
    }
}
