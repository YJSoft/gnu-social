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

namespace Plugin\ActivityPub\Util;

use App\Core\ActorLocalRoles;
use App\Core\DB;
use App\Entity\Actor;
use App\Util\Common;
use Plugin\ActivityPub\Entity\ActivitypubRsa;

/**
 * Who requests that aren't from anyone in particular come from: this instance itself
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class InstanceActor
{
    /**
     * Registering it is forbidden in the configuration
     */
    public const NICKNAME = 'instance_actor';

    public static function get(): Actor
    {
        $criteria = ['nickname' => self::NICKNAME, 'type' => Actor::BOT, 'is_local' => true];
        $actor    = DB::findOneBy(Actor::class, $criteria, return_null: true);
        if (\is_null($actor)) {
            $actor = DB::wrapInTransaction(function () use ($criteria) {
                DB::persist($new = Actor::create([...$criteria, 'fullname' => Common::config('site', 'name'), 'roles' => ActorLocalRoles::VISITOR]));
                return $new;
            });
            ActivitypubRsa::getByActor($actor); // Other servers will ask for it before we answer to this request
        }
        return $actor;
    }

    public static function is(Actor $actor): bool
    {
        return $actor->getIsLocal() && $actor->getType() === Actor::BOT && $actor->getNickname() === self::NICKNAME;
    }
}
