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

namespace App\Util;

use App\Core\Cache;
use App\Core\DB;
use App\Util\Exception\NotFoundException;

/**
 * For entities identified in URLs by a UUID, as their number can be guessed. That's only used in the database
 *
 * Their `schemaDef` needs the field and the unique key. The field can be null if there are some from before there were
 * UUIDs that have to keep their URL, as other servers know them by it. Those, and only those, are identified by number
 *
 * @copyright 2026 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
trait HasUuid
{
    private ?string $uuid;

    public function __construct()
    {
        // Not called when it comes from the database
        $this->uuid = Common::uuid();
    }

    public function setUuid(?string $uuid): self
    {
        $this->uuid = $uuid;
        return $this;
    }

    public function getUuid(): ?string
    {
        return $this->uuid;
    }

    /**
     * What identifies it in URLs
     */
    public function getPublicId(): string
    {
        return $this->uuid ?? (string) $this->getId();
    }

    /**
     * @throws NotFoundException
     */
    public static function idFromPublic(string $public_id): int
    {
        return DB::findOneBy(self::class, ctype_digit($public_id) ? ['id' => (int) $public_id, 'uuid' => null] : ['uuid' => $public_id])->getId();
    }

    /**
     * @throws NotFoundException
     */
    public static function uuidFromId(int $id): string
    {
        return Cache::get(self::schemaName() . "-uuid-{$id}", fn () => DB::findOneBy(self::class, ['id' => $id])->getPublicId());
    }
}
