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

namespace Component\Moderation\Entity;

use App\Core\Entity;
use DateTimeInterface;

/**
 * Where one of ours signed up, logged in or used the site from, so that moderators can tell which accounts are of the same person
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActorIp extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $actor_id;
    private string $ip;
    private string $first_use;
    private int $uses = 1;
    private DateTimeInterface $first_seen;
    private DateTimeInterface $last_seen;

    public function setActorId(int $actor_id): self
    {
        $this->actor_id = $actor_id;
        return $this;
    }

    public function getActorId(): int
    {
        return $this->actor_id;
    }

    public function setIp(string $ip): self
    {
        $this->ip = $ip;
        return $this;
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    public function setFirstUse(string $first_use): self
    {
        $this->first_use = $first_use;
        return $this;
    }

    public function getFirstUse(): string
    {
        return $this->first_use;
    }

    public function setUses(int $uses): self
    {
        $this->uses = $uses;
        return $this;
    }

    public function getUses(): int
    {
        return $this->uses;
    }

    public function setFirstSeen(DateTimeInterface $first_seen): self
    {
        $this->first_seen = $first_seen;
        return $this;
    }

    public function getFirstSeen(): DateTimeInterface
    {
        return $this->first_seen;
    }

    public function setLastSeen(DateTimeInterface $last_seen): self
    {
        $this->last_seen = $last_seen;
        return $this;
    }

    public function getLastSeen(): DateTimeInterface
    {
        return $this->last_seen;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    public static function schemaDef(): array
    {
        return [
            'name'        => 'actor_ip',
            'description' => 'Addresses each of our accounts was used from',
            'fields'      => [
                'actor_id'   => ['type' => 'int', 'not null' => true, 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'one to one', 'description' => 'whose it is'],
                'ip'         => ['type' => 'varchar', 'length' => 45, 'not null' => true, 'description' => 'IPv4 or IPv6 address'],
                'first_use'  => ['type' => 'varchar', 'length' => 16, 'not null' => true, 'description' => 'what it was first used for: register, login or use'],
                'uses'       => ['type' => 'int', 'not null' => true, 'default' => 1, 'description' => 'how many times it was seen, at most once every few minutes'],
                'first_seen' => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'when it was first used'],
                'last_seen'  => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'when it was last used'],
            ],
            'primary key' => ['actor_id', 'ip'],
            'indexes'     => ['actor_ip_ip_idx' => ['ip']],
        ];
    }
}
