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
 * ActivityPub implementation for GNU social
 *
 * @package   GNUsocial
 * @category  ActivityPub
 *
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @copyright 2018-2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\ActivityPub\Controller;

use App\Core\DB;
use App\Util\Common;

use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Router;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Util\Exception\ClientException;
use Component\Notification\Entity\Notification;
use Plugin\ActivityPub\Util\OrderedCollectionController;
use Symfony\Component\HttpFoundation\Request;

/**
 * ActivityPub Outbox Handler
 *
 * @copyright 2018-2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Outbox extends OrderedCollectionController
{
    /**
     * Create an Inbox Handler to receive something from someone.
     */
    public function viewOutboxByActorId(Request $request, int $gsactor_id): array
    {
        $actor = Actor::getById($gsactor_id);
        if (\is_null($actor)) {
            throw new ClientException(_m('No such actor.'), 404);
        } elseif (!$actor->getIsLocal()) {
            throw new ClientException(_m('We have no authority over a remote actor\'s outbox.'), 400);
        }

        $this->actor_id = $gsactor_id;

        Log::debug('ActivityPub Outbox: Received a GET request.');

        $page     = $this->int('page') ?? 0;
        $per_page = Common::config('feeds', 'entries_per_page');
        $args     = [$actor, $per_page + 1, (max($page, 1) - 1) * $per_page];
        if ($actor->getType() !== Actor::GROUP) {
            $activities  = Activity::getAllActivitiesByActor(...$args);
            $this->total = DB::count(Activity::class, ['actor_id' => $actor->getId()]);
        } else {
            $activities = Notification::getAllActivitiesTargetedAtActor(...$args);
        }
        $this->has_more = \count($activities) > $per_page;

        foreach (\array_slice($activities, 0, $per_page) as $act) {
            $this->ordered_items[] = Router::url('activity_view', ['activity_id' => $act->getPublicId()], ROUTER::ABSOLUTE_URL);
        }

        $this->route      = 'activitypub_actor_outbox';
        $this->route_args = ['gsactor_id' => $actor->getId(), 'page' => $page];

        return $this->handle($request);
    }
}
