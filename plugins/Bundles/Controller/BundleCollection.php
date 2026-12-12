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

namespace Plugin\Bundles\Controller;

use App\Util\Exception\ClientException;
use function App\Core\I18n\_m;
use Plugin\Bundles\Entity\BundleCollectionEntry;

use App\Core\DB;
use App\Core\Router;
use Component\Collection\Util\Controller\MetaCollectionController;
use Plugin\Bundles\Entity\BundleCollection as BundleCollectionEntity;

/**
 * @extends MetaCollectionController<BundleCollectionEntity>
 */
class BundleCollection extends MetaCollectionController
{
    protected const SLUG         = 'bundle';
    protected const PLURAL_SLUG  = 'bundles';
    protected string $page_title = 'Bundles';

    public function getCollectionUrl(int $owner_id, ?string $owner_nickname, int $collection_id): string
    {
        if (\is_null($owner_nickname)) {
            return Router::url(
                'bundle_notes_view_by_actor_id',
                ['actor_id' => $owner_id, 'cid' => BundleCollectionEntity::uuidFromId($collection_id)],
            );
        }
        return Router::url(
            'bundle_notes_view_by_nickname',
            ['nickname' => $owner_nickname, 'cid' => BundleCollectionEntity::uuidFromId($collection_id)],
        );
    }

    public function getCollectionItems(int $owner_id, int $collection_id): array
    {
        return [
            '_template' => 'collection/notes.html.twig',
            'notes'     => $this->queryNotes(
                'note.id IN (SELECT entry.note_id FROM ' . BundleCollectionEntry::class . ' entry WHERE entry.bundle_collection_id = :bundle_id)',
                ['bundle_id' => $collection_id],
            ),
        ];
    }

    public function getCollectionsByActorId(int $owner_id): array
    {
        return DB::findBy(BundleCollectionEntity::class, ['actor_id' => $owner_id], order_by: ['id' => 'desc']);
    }

    public function getCollectionBy(int $owner_id, int|string $collection_id): BundleCollectionEntity
    {
        return DB::findOneBy(BundleCollectionEntity::class, [\is_int($collection_id) ? 'id' : 'uuid' => $collection_id, 'actor_id' => $owner_id], return_null: true)
            ?? throw new ClientException(_m('No such bundle.'), 404);
    }

    public function createCollection(int $owner_id, string $name, array $data = []): bool
    {
        DB::persist(BundleCollectionEntity::create([
            'name'     => $name,
            'actor_id' => $owner_id,
        ]));

        return true;
    }

    public function setCollectionName(int $actor_id, ?string $actor_nickname, BundleCollectionEntity $collection, string $name): void
    {
        $collection->setName($name);
    }

    public function removeCollection(int $actor_id, ?string $actor_nickname, BundleCollectionEntity $collection): void
    {
        foreach (DB::findBy(BundleCollectionEntry::class, ['bundle_collection_id' => $collection->getId()]) as $entry) {
            DB::remove($entry);
        }
        DB::remove($collection);
    }
}
