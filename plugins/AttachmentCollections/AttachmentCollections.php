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
/**
 * Attachments Albums for GNU social
 *
 * @package   GNUsocial
 * @category  Plugin
 *
 * @author    Phablulo <phablulo@gmail.com>
 * @copyright 2018-2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\AttachmentCollections;

use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Modules\Plugin;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\Feed;
use App\Entity\LocalUser;
use App\Util\Nickname;
use Component\Collection\Util\MetaCollectionTrait;
use EventResult;
use Plugin\AttachmentCollections\Controller\AttachmentCollections as AttachmentCollectionsController;
use Plugin\AttachmentCollections\Entity\AttachmentCollection;
use Plugin\AttachmentCollections\Entity\AttachmentCollectionEntry;
use Symfony\Component\HttpFoundation\Request;

class AttachmentCollections extends Plugin
{
    /** @phpstan-use MetaCollectionTrait<AttachmentCollection> */
    use MetaCollectionTrait;
    protected const SLUG        = 'collection';
    protected const PLURAL_SLUG = 'collections';

    /**
     * @param array<string, mixed> $vars
     */
    protected function createCollection(Actor $owner, array $vars, string $name): void
    {
        $col = AttachmentCollection::create([
            'name'     => $name,
            'actor_id' => $owner->getId(),
        ]);
        DB::persist($col);
        DB::persist(AttachmentCollectionEntry::create([
            'attachment_id'            => $vars['vars']['attachment_id'],
            'note_id'                  => $vars['vars']['note_id'],
            'attachment_collection_id' => $col->getId(),
        ]));
    }

    /**
     * @param array<string, mixed> $vars
     * @param int[]                $items
     * @param array<string, mixed> $collections
     */
    protected function removeItem(Actor $owner, array $vars, array $items, array $collections): bool
    {
        foreach (DB::findBy(AttachmentCollectionEntry::class, [
            'attachment_id'            => $vars['vars']['attachment_id'],
            'note_id'                  => $vars['vars']['note_id'],
            'attachment_collection_id' => array_values(array_intersect($items, $collections)), // Only the ones owned by this user
        ]) as $entry) {
            DB::remove($entry);
        }
        return true;
    }

    /**
     * @param array<string, mixed> $vars
     * @param int[]                $items
     * @param array<string, mixed> $collections
     */
    protected function addItem(Actor $owner, array $vars, array $items, array $collections): void
    {
        foreach ($items as $id) {
            // prevent user from putting something in a collection (s)he doesn't own:
            if (\in_array($id, $collections)) {
                DB::persist(AttachmentCollectionEntry::create([
                    'attachment_id'            => $vars['vars']['attachment_id'],
                    'note_id'                  => $vars['vars']['note_id'],
                    'attachment_collection_id' => $id,
                ]));
            }
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    protected function shouldAddToRightPanel(Actor $user, array $vars, Request $request): bool
    {
        return $vars['path'] === 'note_attachment_show';
    }

    /**
     * @param array<string, mixed> $vars
     *
     * @return ($ids_only is true ? int[] : AttachmentCollection[])
     */
    protected function getCollectionsBy(Actor $owner, ?array $vars = null, bool $ids_only = false): array
    {
        $qb = DB::createQueryBuilder()->select('c')->from(AttachmentCollection::class, 'c')
            ->where('c.actor_id = :actor_id')->setParameter('actor_id', $owner->getId());
        if (!\is_null($vars)) {
            $qb->andWhere('c.id IN (SELECT e.attachment_collection_id FROM ' . AttachmentCollectionEntry::class . ' e WHERE e.attachment_id = :attachment_id AND e.note_id = :note_id)')
                ->setParameter('attachment_id', $vars['vars']['attachment_id'])
                ->setParameter('note_id', $vars['vars']['note_id']);
        }
        $collections = $qb->getQuery()->getResult();
        return $ids_only ? array_map(fn (AttachmentCollection $c) => $c->getId(), $collections) : $collections;
    }

    public function onAddRoute(Router $r): EventResult
    {
        // View all collections by actor id and nickname
        $r->connect(
            id: 'collections_view_by_actor_id',
            uri_path: '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/collections',
            target: [AttachmentCollectionsController::class, 'collectionsViewByActorId'],
        );
        $r->connect(
            id: 'collections_view_by_nickname',
            uri_path: '/@{nickname<' . Nickname::DISPLAY_FMT . '>}/collections',
            target: [AttachmentCollectionsController::class, 'collectionsViewByActorNickname'],
        );
        // View notes from a collection by actor id and nickname
        $r->connect(
            id: 'collection_notes_view_by_actor_id',
            uri_path: '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/collections/{cid<' . Router::UUID_REGEX . '>}',
            target: [AttachmentCollectionsController::class, 'collectionsEntryViewNotesByActorId'],
        );
        $r->connect(
            id: 'collection_notes_view_by_nickname',
            uri_path: '/@{nickname<' . Nickname::DISPLAY_FMT . '>}/collections/{cid<' . Router::UUID_REGEX . '>}',
            target: [AttachmentCollectionsController::class, 'collectionsEntryViewNotesByNickname'],
        );
        return Event::next;
    }

    public function onCreateDefaultFeeds(int $actor_id, LocalUser $user, int &$ordering): EventResult
    {
        DB::persist(Feed::create([
            'actor_id' => $actor_id,
            'url'      => Router::url($route = 'collections_view_by_nickname', ['nickname' => $user->getNickname()]),
            'route'    => $route,
            'title'    => _m('Attachment Collections'),
            'ordering' => $ordering++,
        ]));
        return Event::next;
    }
}
