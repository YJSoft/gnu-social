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

namespace Plugin\Bundles;

use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Modules\Plugin;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\Feed;
use App\Entity\LocalUser;
use App\Entity\Note;

use App\Util\Nickname;
use Component\Collection\Util\MetaCollectionTrait;
use EventResult;
use Plugin\Bundles\Controller\BundleCollection as BundleCollectionController;
use Plugin\Bundles\Entity\BundleCollection;
use Plugin\Bundles\Entity\BundleCollectionEntry;
use Symfony\Component\HttpFoundation\Request;

class Bundles extends Plugin
{
    /**
     * @phpstan-use MetaCollectionTrait<BundleCollection>
     */
    use MetaCollectionTrait;
    protected const SLUG        = 'bundle';
    protected const PLURAL_SLUG = 'bundles';

    /**
     * @param array<string, mixed> $vars
     */
    protected function createCollection(Actor $owner, array $vars, string $name): void
    {
        $column = BundleCollection::create([
            'name'     => $name,
            'actor_id' => $owner->getId(),
        ]);
        DB::persist($column);
        DB::persist(BundleCollectionEntry::create(args: [
            'note_id'              => $vars['vars']['note_id'],
            'bundle_collection_id' => $column->getId(),
        ]));
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<int>           $items
     * @param array<mixed>         $collections
     */
    protected function removeItem(Actor $owner, array $vars, array $items, array $collections): bool
    {
        foreach (DB::findBy(BundleCollectionEntry::class, [
            'note_id'              => $vars['vars']['note_id'],
            'bundle_collection_id' => array_values(array_intersect($items, $collections)), // Only the ones owned by this user
        ]) as $entry) {
            DB::remove($entry);
        }
        return true;
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<int>           $items
     * @param array<int>           $collections
     */
    protected function addItem(Actor $owner, array $vars, array $items, array $collections): void
    {
        foreach ($items as $id) {
            // prevent user from putting something in a collection (s)he doesn't own:
            if (\in_array($id, $collections)) {
                DB::persist(BundleCollectionEntry::create(args: [
                    'note_id'              => $vars['vars']['note_id'],
                    'bundle_collection_id' => $id,
                ]));
            }
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    protected function shouldAddToRightPanel(Actor $user, array $vars, Request $request): bool
    {
        return $vars['path'] === 'note_view' && isset($vars['vars']['note_id']);
    }

    /**
     * @param null|array<string, mixed> $vars
     *
     * @return ($ids_only is true ? int[] : BundleCollection[])
     */
    protected function getCollectionsBy(Actor $owner, ?array $vars = null, bool $ids_only = false): array
    {
        $qb = DB::createQueryBuilder()->select('c')->from(BundleCollection::class, 'c')
            ->where('c.actor_id = :actor_id')->setParameter('actor_id', $owner->getId());
        if (!\is_null($vars)) {
            $qb->andWhere('c.id IN (SELECT e.bundle_collection_id FROM ' . BundleCollectionEntry::class . ' e WHERE e.note_id = :note_id)')
                ->setParameter('note_id', $vars['vars']['note_id']);
        }
        $collections = $qb->getQuery()->getResult();
        return $ids_only ? array_map(fn (BundleCollection $c) => $c->getId(), $collections) : $collections;
    }

    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('bundles_view_by_actor_id', '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/bundles', [BundleCollectionController::class, 'collectionsViewByActorId']);
        $r->connect('bundles_view_by_nickname', '/@{nickname<' . Nickname::DISPLAY_FMT . '>}/bundles', [BundleCollectionController::class, 'collectionsViewByActorNickname']);
        $r->connect('bundle_notes_view_by_actor_id', '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/bundles/{cid<' . Router::UUID_REGEX . '>}', [BundleCollectionController::class, 'collectionsEntryViewNotesByActorId']);
        $r->connect('bundle_notes_view_by_nickname', '/@{nickname<' . Nickname::DISPLAY_FMT . '>}/bundles/{cid<' . Router::UUID_REGEX . '>}', [BundleCollectionController::class, 'collectionsEntryViewNotesByNickname']);
        return Event::next;
    }

    public function onCreateDefaultFeeds(int $actor_id, LocalUser $user, int &$ordering): EventResult
    {
        DB::persist(Feed::create([
            'actor_id' => $actor_id,
            'url'      => Router::url($route = 'bundles_view_by_nickname', ['nickname' => $user->getNickname()]),
            'route'    => $route,
            'title'    => _m('Bundles'),
            'ordering' => $ordering++,
        ]));
        return Event::next;
    }

    /**
     * Deleted notes are no longer in any bundle
     */
    public function onNoteDeleteRelated(Note &$note, Actor $actor): EventResult
    {
        foreach (DB::findBy(BundleCollectionEntry::class, ['note_id' => $note->getId()]) as $entry) {
            DB::remove($entry);
        }
        return Event::next;
    }
}
