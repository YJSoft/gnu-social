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

namespace Plugin\ActivityPub\Entity;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Entity;
use App\Entity\Note;
use DateTimeInterface;

/**
 * That a note quotes another, as told by other servers
 *
 * Whether it can be shown along with the note depends on who's quoted, see FEP-044f
 *
 * @copyright 2026 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActivitypubQuote extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $note_id;
    private string $quoted_uri;
    private ?int $quoted_id            = null;
    private ?string $authorization_uri = null;
    private string $state              = self::PENDING;
    private ?string $rendered          = null;
    private DateTimeInterface $created;
    private DateTimeInterface $modified;

    public function setNoteId(int $note_id): self
    {
        $this->note_id = $note_id;
        return $this;
    }

    public function getNoteId(): int
    {
        return $this->note_id;
    }

    public function setQuotedUri(string $quoted_uri): self
    {
        $this->quoted_uri = $quoted_uri;
        return $this;
    }

    public function getQuotedUri(): string
    {
        return $this->quoted_uri;
    }

    public function setQuotedId(?int $quoted_id): self
    {
        $this->quoted_id = $quoted_id;
        return $this;
    }

    public function getQuotedId(): ?int
    {
        return $this->quoted_id;
    }

    public function setAuthorizationUri(?string $authorization_uri): self
    {
        $this->authorization_uri = $authorization_uri;
        return $this;
    }

    public function getAuthorizationUri(): ?string
    {
        return $this->authorization_uri;
    }

    public function setState(string $state): self
    {
        $this->state = $state;
        return $this;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function setRendered(?string $rendered): self
    {
        $this->rendered = $rendered;
        return $this;
    }

    public function getRendered(): ?string
    {
        return $this->rendered;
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

    /**
     * Not checked yet
     */
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    /**
     * Who's quoted doesn't allow it, or it isn't available
     */
    public const REJECTED = 'rejected';

    public static function cacheKey(int $note_id): string
    {
        return "activitypub-quote-{$note_id}";
    }

    public static function getByNoteId(int $note_id): ?self
    {
        $quote = Cache::get(self::cacheKey($note_id), fn () => DB::findOneBy(self::class, ['note_id' => $note_id], return_null: true) ?? false);
        return $quote === false ? null : $quote;
    }

    /**
     * What's quoted, if it can be shown
     */
    public function getQuoted(): ?Note
    {
        return $this->getState() === self::ACCEPTED && !\is_null($this->getQuotedId())
            ? DB::findOneBy(Note::class, ['id' => $this->getQuotedId()], return_null: true)
            : null;
    }

    public static function schemaDef(): array
    {
        return [
            'name'        => 'activitypub_quote',
            'description' => 'Notes from other servers that quote another',
            'fields'      => [
                'note_id'           => ['type' => 'int', 'foreign key' => true, 'target' => 'Note.id', 'multiplicity' => 'one to one', 'not null' => true, 'description' => 'the one with the quote'],
                'quoted_uri'        => ['type' => 'text', 'not null' => true, 'description' => 'URI of what is quoted'],
                'quoted_id'         => ['type' => 'int', 'description' => 'the note that is quoted, if we have it. It may have been deleted'],
                'authorization_uri' => ['type' => 'text', 'description' => 'URI of what shows that it was allowed by who is quoted'],
                'state'             => ['type' => 'varchar', 'length' => 16, 'not null' => true, 'default' => 'pending', 'description' => 'pending, accepted or rejected'],
                'rendered'          => ['type' => 'text', 'description' => 'the note without the link for who does not support quotes'],
                'created'           => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
                'modified'          => ['type' => 'timestamp', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was modified'],
            ],
            'primary key' => ['note_id'],
            'indexes'     => [
                'activitypub_quote_quoted_id_idx'         => ['quoted_id'],
                'activitypub_quote_authorization_uri_idx' => ['authorization_uri'],
            ],
        ];
    }
}
