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
 * Every decision of the moderators, who made it and why
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ModerationLog extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $id;
    private ?int $moderator_id = null;
    private int $target_id;
    private string $action;
    private ?string $reason = null;
    private DateTimeInterface $created;

    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setModeratorId(?int $moderator_id): self
    {
        $this->moderator_id = $moderator_id;
        return $this;
    }

    public function getModeratorId(): ?int
    {
        return $this->moderator_id;
    }

    public function setTargetId(int $target_id): self
    {
        $this->target_id = $target_id;
        return $this;
    }

    public function getTargetId(): int
    {
        return $this->target_id;
    }

    public function setAction(string $action): self
    {
        $this->action = $action;
        return $this;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function setReason(?string $reason): self
    {
        $this->reason = $reason;
        return $this;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setCreated(DateTimeInterface $created): self
    {
        $this->created = $created;
        return $this;
    }

    public function getCreated(): DateTimeInterface
    {
        return $this->created;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    public static function schemaDef(): array
    {
        return [
            'name'        => 'moderation_log',
            'description' => 'What moderators did, to whom and why',
            'fields'      => [
                'id'           => ['type' => 'serial', 'not null' => true],
                'moderator_id' => ['type' => 'int', 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'many to one', 'description' => 'who did it, null if it was done from the command line'],
                'target_id'    => ['type' => 'int', 'not null' => true, 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'many to one', 'description' => 'to whom'],
                'action'       => ['type' => 'varchar', 'length' => 32, 'not null' => true, 'description' => 'silence, unsilence, suspend, unsuspend, delete or note'],
                'reason'       => ['type' => 'text', 'description' => 'why'],
                'created'      => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
            ],
            'primary key' => ['id'],
            'indexes'     => [
                'moderation_log_target_idx'  => ['target_id', 'created'],
                'moderation_log_created_idx' => ['created'],
            ],
        ];
    }
}
