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

namespace Plugin\AttachmentCollections\Controller;

use App\Core\DB;
use function App\Core\I18n\_m;
use App\Core\Router;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;

use Component\Attachment\Entity\Attachment;
use Component\Collection\Util\Controller\MetaCollectionController;
use Plugin\AttachmentCollections\Entity\AttachmentCollection;
use Plugin\AttachmentCollections\Entity\AttachmentCollectionEntry;

/**
 * @extends MetaCollectionController<AttachmentCollection>
 */
class AttachmentCollections extends MetaCollectionController
{
    public function createCollection(int $owner_id, string $name, array $data = []): bool
    {
        DB::persist(AttachmentCollection::create([
            'name'     => $name,
            'actor_id' => $owner_id,
        ]));

        return true;
    }

    public function getCollectionUrl(int $owner_id, ?string $owner_nickname, int $collection_id): string
    {
        if (\is_null($owner_nickname)) {
            return Router::url(
                'collection_notes_view_by_actor_id',
                ['actor_id' => $owner_id, 'cid' => AttachmentCollection::uuidFromId($collection_id)],
            );
        }
        return Router::url(
            'collection_notes_view_by_nickname',
            ['nickname' => $owner_nickname, 'cid' => AttachmentCollection::uuidFromId($collection_id)],
        );
    }

    public function getCollectionItems(int $owner_id, int $collection_id): array
    {
        $actor       = Common::actor();
        $attachments = [];
        $notes       = [];
        foreach (DB::findBy(AttachmentCollectionEntry::class, ['attachment_collection_id' => $collection_id], order_by: ['id' => 'desc']) as $entry) {
            $note       = Note::getById($entry->getNoteId());
            $attachment = DB::findOneBy(Attachment::class, ['id' => $entry->getAttachmentId()], return_null: true);
            // Whoever is looking at the collection might not have access to everything its owner does
            if (!\is_null($note) && !\is_null($attachment) && $note->isVisibleTo($actor)) {
                $attachments[] = $attachment;
                $notes[]       = $note;
            }
        }

        return ['_template' => 'AttachmentCollections/collection_entry_view.html.twig', 'attachments' => $attachments, 'bare_notes' => $notes];
    }

    /**
     * @return AttachmentCollection[]
     */
    public function getCollectionsByActorId(int $owner_id): array
    {
        return DB::findBy(AttachmentCollection::class, ['actor_id' => $owner_id], order_by: ['id' => 'desc']);
    }

    public function getCollectionBy(int $owner_id, int|string $collection_id): AttachmentCollection
    {
        return DB::findOneBy(AttachmentCollection::class, [\is_int($collection_id) ? 'id' : 'uuid' => $collection_id, 'actor_id' => $owner_id], return_null: true)
            ?? throw new ClientException(_m('No such collection.'), 404);
    }

    public function setCollectionName(int $actor_id, ?string $actor_nickname, AttachmentCollection $collection, string $name): void
    {
        $collection->setName($name);
        DB::persist($collection);
    }

    public function removeCollection(int $actor_id, ?string $actor_nickname, AttachmentCollection $collection): void
    {
        foreach (DB::findBy(AttachmentCollectionEntry::class, ['attachment_collection_id' => $collection->getId()]) as $entry) {
            DB::remove($entry);
        }
        DB::remove($collection);
    }
}
