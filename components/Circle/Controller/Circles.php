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

namespace Component\Circle\Controller;

use function App\Core\I18n\_m;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Component\Circle\Entity\ActorCircleSubscription;
use Component\Circle\Entity\ActorTag;
use Component\Tag\Tag as CompTag;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;

use App\Core\DB;
use App\Core\Router;
use App\Entity\Actor;
use Component\Circle\Entity\ActorCircle;
use Component\Collection\Util\Controller\MetaCollectionController;

/**
 * @extends MetaCollectionController<ActorCircle>
 */
class Circles extends MetaCollectionController
{
    protected const SLUG         = 'circle';
    protected const PLURAL_SLUG  = 'circles';
    protected string $page_title = 'Actor circles';

    protected function getExtraFields(): array
    {
        return [
            ['description', TextType::class, ['label' => _m('Description'), 'required' => false]],
            ['private', CheckboxType::class, ['label' => _m('Private'), 'help' => _m('Only you can see this circle'), 'required' => false]],
        ];
    }

    public function createCollection(int $owner_id, string $name, array $data = []): bool
    {
        \Component\Circle\Circle::createCircle($owner_id, $name, $data['description'] ?? null, $data['private'] ?? false);
        return true;
    }

    public function getCollectionUrl(int $owner_id, ?string $owner_nickname, int $collection_id): string
    {
        return Router::url(
            'actor_circle_view_by_circle_id',
            ['circle_id' => $collection_id],
        );
    }

    /**
     * The notes by the actors in this circle
     */
    public function getCollectionItems(int $owner_id, int $collection_id): array
    {
        return $this->feed(Circle::find(['id' => $collection_id, 'tagger' => $owner_id]));
    }

    /**
     * @return ControllerResultType
     */
    private function feed(ActorCircle $circle): array
    {
        $where = 'actor_tag.tag = :tag AND actor_tag.tagger = ';
        $args  = ['tag' => $circle->getTag()];
        if (\is_null($circle->getTagger())) {
            $where .= 'actor_tag.tagged'; // Self-tag
        } else {
            $where .= ':tagger';
            $args['tagger'] = $circle->getTagger();
        }
        return [
            '_template'  => 'collection/notes.html.twig',
            'page_title' => $circle->getDescription() ?: _m('Circle: {tag}', ['{tag}' => $circle->getTag()]),
            'notes'      => $this->queryNotes('note.actor_id IN (SELECT actor_tag.tagged FROM ' . ActorTag::class . " actor_tag WHERE {$where})", $args),
        ];
    }

    /**
     * @return ControllerResultType
     */
    public function feedByCircleId(int $circle_id): array
    {
        return $this->feed(Circle::find(['id' => $circle_id]));
    }

    /**
     * @return ControllerResultType
     */
    public function feedByTaggerIdAndTag(int $tagger_id, string $tag): array
    {
        return $this->feed(Circle::find(['tagger' => $tagger_id, 'tag' => $tag]));
    }

    /**
     * @return ControllerResultType
     */
    public function feedByTaggerNicknameAndTag(string $nickname, string $tag): array
    {
        return $this->feed(Circle::findByNickname($nickname, $tag));
    }

    /**
     * @return ActorCircle[]
     */
    public function getCollectionsByActorId(int $owner_id): array
    {
        $actor = Common::actor();
        return array_values(array_filter(
            DB::findBy(ActorCircle::class, ['tagger' => $owner_id], order_by: ['id' => 'desc']),
            fn (ActorCircle $circle) => $circle->isVisibleTo($actor),
        ));
    }

    public function getCollectionBy(int $owner_id, int|string $collection_id): ActorCircle
    {
        return Circle::find([\is_int($collection_id) ? 'id' : 'uuid' => $collection_id, 'tagger' => $owner_id]);
    }

    public function setCollectionName(int $actor_id, ?string $actor_nickname, ActorCircle $collection, string $name): void
    {
        $name = CompTag::sanitize($name);
        if ($name === $collection->getTag()) {
            return;
        }
        if (!\is_null(DB::findOneBy(ActorCircle::class, ['tagger' => $actor_id, 'tag' => $name], return_null: true))) {
            throw new ClientException(_m('You already have a circle with that name.'));
        }
        // The tag is part of the primary key, which can't be changed
        foreach ($collection->getActorTags(db_reference: true) as $at) {
            DB::persist(ActorTag::create(['tagger' => $at->getTagger(), 'tagged' => $at->getTagged(), 'tag' => $name]));
            DB::remove($at);
        }
        $collection->setTag($name);
        $collection->invalidateCache();
    }

    public function removeCollection(int $actor_id, ?string $actor_nickname, ActorCircle $collection): void
    {
        $collection->invalidateCache();
        foreach ([...$collection->getActorTags(db_reference: true), ...DB::findBy(ActorCircleSubscription::class, ['circle_id' => $collection->getId()])] as $entry) {
            DB::remove($entry);
        }
        DB::remove($collection);
    }
}
