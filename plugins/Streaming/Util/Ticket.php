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

use App\Util\Common;

/**
 * Says who's looking at a page, since what's connected to doesn't have access to the session
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Ticket
{
    private const VALIDITY = 12 * 3600;

    private static function sign(int $actor_id, int $until): string
    {
        return Common::deriveKey("streaming-ticket:{$actor_id}:{$until}");
    }

    public static function create(?int $actor_id): string
    {
        $until = time() + self::VALIDITY;
        return ($actor_id ?? 0) . ".{$until}." . self::sign($actor_id ?? 0, $until);
    }

    /**
     * @return ?int the actor, 0 if no one was logged in, or null if it's not valid
     */
    public static function check(string $ticket): ?int
    {
        if (preg_match('/^(\d{1,10})\.(\d{1,12})\.([0-9a-f]{64})$/D', $ticket, $matches) !== 1 || (int) $matches[2] < time()) {
            return null;
        }
        return hash_equals(self::sign((int) $matches[1], (int) $matches[2]), $matches[3]) ? (int) $matches[1] : null;
    }
}
