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

namespace Plugin\MastodonApi\Util;

use App\Core\DB;
use App\Core\Entity;
use App\Util\Common;
use DateTime;

/**
 * Identifiers for the API
 *
 * They have to be numbers that are greater for what's newer, as applications sort by them, but shouldn't tell how many of
 * something there are nor allow finding them one by one. So these have the date, followed by something that only we can know
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Id
{
    private const HASHES = 1_000_000_000;

    private static function hash(string $type, int $id): int
    {
        return hexdec(mb_substr(Common::deriveKey("mastodon-api:{$type}:{$id}"), 0, 12)) % self::HASHES;
    }

    /**
     * @param Entity $entity with an id, and a date that doesn't change
     */
    public static function of(Entity $entity): string
    {
        return (string) (min(max($entity->getCreated()->getTimestamp() /* @phpstan-ignore method.notFound */, 1), 9_000_000_000) * self::HASHES + self::hash($entity::schemaName(), $entity->getId()));
    }

    /**
     * @template T of Entity
     *
     * @param class-string<T> $class
     *
     * @return null|T
     */
    public static function find(string $class, string $id): ?Entity
    {
        foreach (DB::findBy($class, ['created' => self::date($id)]) as $entity) {
            if (self::of($entity) === $id) {
                return $entity;
            }
        }
        return null;
    }

    public static function date(string $id): DateTime
    {
        return new DateTime('@' . intdiv((int) $id, self::HASHES));
    }
}
