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

/**
 * Notes that are a reply to another that we couldn't get, so that they
 * can be put in the right conversation if we ever come to know it
 *
 * @copyright 2026 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActivitypubPendingReply extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $note_id;
    private string $parent_uri;

    public function setNoteId(int $note_id): self
    {
        $this->note_id = $note_id;
        return $this;
    }

    public function getNoteId(): int
    {
        return $this->note_id;
    }

    public function setParentUri(string $parent_uri): self
    {
        $this->parent_uri = $parent_uri;
        return $this;
    }

    public function getParentUri(): string
    {
        return $this->parent_uri;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    /**
     * Attach all the notes that were waiting for this one. Needs a flush
     */
    public static function resolve(string $uri, Note $parent): void
    {
        foreach (DB::findBy(self::class, ['parent_uri' => $uri]) as $pending) {
            $note = DB::findOneBy(Note::class, ['id' => $pending->getNoteId()], return_null: true);
            if (!\is_null($note) && \is_null($note->getReplyTo())) {
                // The conversation was started by that note, as its parent wasn't known
                foreach (DB::findBy(Note::class, ['conversation_id' => $note->getConversationId()]) as $member) {
                    $member->setConversationId($parent->getConversationId());
                    Cache::delete(Note::cacheKeys($member->getId())['note']);
                }
                $note->setReplyTo($parent->getId());
            }
            DB::remove($pending);
        }
        Cache::delete(Note::cacheKeys($parent->getId())['replies']);
        Cache::delete(Note::cacheKeys($parent->getId())['replies-count']);
    }

    public static function schemaDef(): array
    {
        return [
            'name'        => 'activitypub_pending_reply',
            'description' => 'Notes whose parent could not be fetched',
            'fields'      => [
                'note_id'    => ['type' => 'int', 'foreign key' => true, 'target' => 'Note.id', 'multiplicity' => 'one to one', 'not null' => true, 'description' => 'the reply'],
                'parent_uri' => ['type' => 'text', 'not null' => true, 'description' => 'URI of the note it replies to'],
            ],
            'primary key' => ['note_id'],
            'indexes'     => [
                'activitypub_pending_reply_parent_uri_idx' => ['parent_uri'],
            ],
        ];
    }
}
