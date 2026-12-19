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
 * What the moderators decided about an actor, ours or of another server. Those without one are as anyone else
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActorModeration extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $actor_id;
    private bool $silenced  = false;
    private bool $suspended = false;
    private bool $deleted   = false;
    private ?string $note   = null;
    private DateTimeInterface $created;
    private DateTimeInterface $modified;

    public function setActorId(int $actor_id): self
    {
        $this->actor_id = $actor_id;
        return $this;
    }

    public function getActorId(): int
    {
        return $this->actor_id;
    }

    public function setSilenced(bool $silenced): self
    {
        $this->silenced = $silenced;
        return $this;
    }

    public function getSilenced(): bool
    {
        return $this->silenced;
    }

    public function setSuspended(bool $suspended): self
    {
        $this->suspended = $suspended;
        return $this;
    }

    public function getSuspended(): bool
    {
        return $this->suspended;
    }

    public function setDeleted(bool $deleted): self
    {
        $this->deleted = $deleted;
        return $this;
    }

    public function getDeleted(): bool
    {
        return $this->deleted;
    }

    public function setNote(?string $note): self
    {
        $this->note = $note;
        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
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

    public function setModified(DateTimeInterface $modified): self
    {
        $this->modified = $modified;
        return $this;
    }

    public function getModified(): DateTimeInterface
    {
        return $this->modified;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    public static function schemaDef(): array
    {
        return [
            'name'        => 'actor_moderation',
            'description' => 'What the moderators decided about an actor',
            'fields'      => [
                'actor_id'  => ['type' => 'int', 'not null' => true, 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'one to one', 'description' => 'who it is about'],
                'silenced'  => ['type' => 'bool', 'not null' => true, 'default' => false, 'description' => 'only those who follow them see what they write'],
                'suspended' => ['type' => 'bool', 'not null' => true, 'default' => false, 'description' => 'can not log in, and nothing of theirs is shown or accepted'],
                'deleted'   => ['type' => 'bool', 'not null' => true, 'default' => false, 'description' => 'what they had is gone, and so is the account. The name stays taken'],
                'note'      => ['type' => 'text', 'description' => 'what the moderators know about them'],
                'created'   => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
                'modified'  => ['type' => 'timestamp', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was modified'],
            ],
            'primary key' => ['actor_id'],
        ];
    }
}
