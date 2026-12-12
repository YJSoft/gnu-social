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

namespace App\Controller;

use App\Core\Controller;
use App\Core\DB;
use function App\Core\I18n\_m;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Symfony\Component\HttpFoundation\Request;

class Activity extends Controller
{
    /**
     * Generic function that handles getting a representation for a note
     */
    private function activity(int $id, callable $handle)
    {
        $activity = DB::findOneBy('activity', ['id' => $id], return_null: true);
        if (\is_null($activity)) {
            throw new ClientException(_m('No such activity.'), code: 404);
        } else {
            $object = $activity->getObjectType() === 'note' ? DB::findOneBy(Note::class, ['id' => $activity->getObjectId()], return_null: true) : null;
            if (!\is_null($object) && !$object->isVisibleTo(Common::actor())) {
                throw new ClientException(_m('You don\'t have permissions to view this activity.'), 401);
            }
            return $handle($activity, $object);
        }
    }

    /**
     * The page where the note and it's info is shown
     */
    public function ActivityShow(Request $request, int $activity_id)
    {
        return $this->activity($activity_id, fn ($activity, $note) => ['_template' => 'activity/view.html.twig', 'activity' => $activity, 'actor' => Actor::getById($activity->getActorId()), 'note' => $note]);
    }
}
