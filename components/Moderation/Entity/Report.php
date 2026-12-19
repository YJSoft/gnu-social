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

use App\Core\DB;
use App\Core\Entity;
use App\Entity\Actor;
use App\Entity\Note;
use DateTimeInterface;

/**
 * Someone telling the moderators about an account, and maybe some of its notes. It's made here, or another server
 * sends it (a Flag), and ours can also be sent to the server of whoever they're about
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Report extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $id;
    private int $reporter_id;
    private int $target_id;
    private ?string $note_ids   = null;
    private ?string $comment    = null;
    private ?string $uri        = null;
    private bool $is_local      = true;
    private bool $forwarded     = false;
    private string $status      = 'open';
    private ?int $resolved_by   = null;
    private ?string $resolution = null;
    private DateTimeInterface $created;
    private DateTimeInterface $modified;

    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setReporterId(int $reporter_id): self
    {
        $this->reporter_id = $reporter_id;
        return $this;
    }

    public function getReporterId(): int
    {
        return $this->reporter_id;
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

    public function setNoteIds(?string $note_ids): self
    {
        $this->note_ids = $note_ids;
        return $this;
    }

    public function getNoteIds(): ?string
    {
        return $this->note_ids;
    }

    public function setComment(?string $comment): self
    {
        $this->comment = $comment;
        return $this;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setUri(?string $uri): self
    {
        $this->uri = $uri;
        return $this;
    }

    public function getUri(): ?string
    {
        return $this->uri;
    }

    public function setIsLocal(bool $is_local): self
    {
        $this->is_local = $is_local;
        return $this;
    }

    public function getIsLocal(): bool
    {
        return $this->is_local;
    }

    public function setForwarded(bool $forwarded): self
    {
        $this->forwarded = $forwarded;
        return $this;
    }

    public function getForwarded(): bool
    {
        return $this->forwarded;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setResolvedBy(?int $resolved_by): self
    {
        $this->resolved_by = $resolved_by;
        return $this;
    }

    public function getResolvedBy(): ?int
    {
        return $this->resolved_by;
    }

    public function setResolution(?string $resolution): self
    {
        $this->resolution = $resolution;
        return $this;
    }

    public function getResolution(): ?string
    {
        return $this->resolution;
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

    public function getReporter(): ?Actor
    {
        return Actor::getById($this->reporter_id);
    }

    public function getTarget(): ?Actor
    {
        return Actor::getById($this->target_id);
    }

    /**
     * @return int[]
     */
    public function getNoteIdList(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $this->note_ids ?? ''))));
    }

    /**
     * Those that still exist
     *
     * @return Note[]
     */
    public function getNotes(): array
    {
        $ids = $this->getNoteIdList();
        return $ids === [] ? [] : DB::findBy(Note::class, ['id' => $ids], order_by: ['id' => 'DESC']);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public static function schemaDef(): array
    {
        return [
            'name'        => 'report',
            'description' => 'What someone told the moderators about an account and its notes',
            'fields'      => [
                'id'          => ['type' => 'serial', 'not null' => true],
                'reporter_id' => ['type' => 'int', 'not null' => true, 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'many to one', 'description' => 'who reported it; for those from other servers, what sent it, usually the server itself'],
                'target_id'   => ['type' => 'int', 'not null' => true, 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'many to one', 'description' => 'who it is about'],
                'note_ids'    => ['type' => 'text', 'description' => 'the notes it is about, separated by commas'],
                'comment'     => ['type' => 'text', 'description' => 'what the reporter said'],
                'uri'         => ['type' => 'text', 'description' => 'the id of the Flag, sent or received'],
                'is_local'    => ['type' => 'bool', 'not null' => true, 'default' => true, 'description' => 'whether it was made here'],
                'forwarded'   => ['type' => 'bool', 'not null' => true, 'default' => false, 'description' => 'whether it was sent to the server of who it is about'],
                'status'      => ['type' => 'varchar', 'length' => 16, 'not null' => true, 'default' => 'open', 'description' => 'open or resolved'],
                'resolved_by' => ['type' => 'int', 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'many to one', 'description' => 'the moderator who resolved it'],
                'resolution'  => ['type' => 'text', 'description' => 'what the moderators said about it'],
                'created'     => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
                'modified'    => ['type' => 'timestamp', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was modified'],
            ],
            'primary key' => ['id'],
            'indexes'     => [
                'report_status_idx' => ['status', 'id'],
                'report_target_idx' => ['target_id'],
            ],
        ];
    }
}
