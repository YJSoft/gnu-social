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

use App\Core\Entity;
use App\Core\Router;
use App\Entity\Note;
use DateTimeInterface;

/**
 * That someone from another server was allowed to quote one of our notes, which others check with us. See FEP-044f
 *
 * @copyright 2026 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActivitypubQuoteAuthorization extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private string $uuid;
    private int $note_id;
    private string $quoting_uri;
    private DateTimeInterface $created;

    public function setUuid(string $uuid): self
    {
        $this->uuid = $uuid;
        return $this;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function setNoteId(int $note_id): self
    {
        $this->note_id = $note_id;
        return $this;
    }

    public function getNoteId(): int
    {
        return $this->note_id;
    }

    public function setQuotingUri(string $quoting_uri): self
    {
        $this->quoting_uri = $quoting_uri;
        return $this;
    }

    public function getQuotingUri(): string
    {
        return $this->quoting_uri;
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

    private const CONTEXT = [
        'https://www.w3.org/ns/activitystreams',
        [
            'gts'                => 'https://gotosocial.org/ns#',
            'QuoteAuthorization' => 'https://w3id.org/fep/044f#QuoteAuthorization',
            'interactingObject'  => ['@id' => 'gts:interactingObject', '@type' => '@id'],
            'interactionTarget'  => ['@id' => 'gts:interactionTarget', '@type' => '@id'],
        ],
    ];

    public function getUri(): string
    {
        return Router::url('activitypub_quote_authorization', ['uuid' => $this->getUuid()], Router::ABSOLUTE_URL);
    }

    public function toArray(): array
    {
        $note = Note::getById($this->getNoteId());
        return [
            '@context'          => self::CONTEXT,
            'id'                => $this->getUri(),
            'type'              => 'QuoteAuthorization',
            'attributedTo'      => $note->getActor()->getUri(Router::ABSOLUTE_URL),
            'interactingObject' => $this->getQuotingUri(),
            'interactionTarget' => $note->getUrl(),
        ];
    }

    public static function schemaDef(): array
    {
        return [
            'name'        => 'activitypub_quote_authorization',
            'description' => 'Quotes of our notes that were allowed',
            'fields'      => [
                'uuid'        => ['type' => 'guid', 'not null' => true, 'description' => 'what identifies it'],
                'note_id'     => ['type' => 'int', 'foreign key' => true, 'target' => 'Note.id', 'multiplicity' => 'many to one', 'not null' => true, 'description' => 'the note that is quoted'],
                'quoting_uri' => ['type' => 'text', 'not null' => true, 'description' => 'URI of the note with the quote'],
                'created'     => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
            ],
            'primary key' => ['uuid'],
            'indexes'     => [
                'activitypub_quote_authorization_note_id_idx' => ['note_id'],
            ],
        ];
    }
}
