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

namespace Component\Circle;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Modules\Component;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\Feed;
use App\Entity\LocalUser;
use App\Util\Nickname;
use Component\Circle\Controller as CircleController;
use Component\Circle\Entity\ActorCircle;
use Component\Circle\Entity\ActorCircleSubscription;
use Component\Circle\Entity\ActorTag;
use Component\Collection\Util\MetaCollectionTrait;
use Component\Tag\Tag;
use EventResult;
use Functional as F;
use Symfony\Component\HttpFoundation\Request;

/**
 * Component responsible for handling and representing ActorCircles and ActorTags
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @author    Phablulo <phablulo@gmail.com>
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Circle extends Component
{
    /** @phpstan-use MetaCollectionTrait<ActorCircle> */
    use MetaCollectionTrait;
    public const TAG_CIRCLE_REGEX = '/' . Nickname::BEFORE_MENTIONS . '@#([\pL\pN_\-\.]{1,64})/';
    protected const SLUG          = 'circle';
    protected const PLURAL_SLUG   = 'circles';

    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('actor_circle_view_by_circle_id', '/circle/{circle_id<' . Router::UUID_REGEX . '>}', [CircleController\Circle::class, 'circleById']);
        // View circle members by (tagger id or nickname) and tag
        $r->connect('actor_circle_view_by_circle_tagger_id_tag', '/circle/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/{tag<' . Tag::TAG_SLUG_REGEX . '>}', [CircleController\Circle::class, 'circleByTaggerIdAndTag']);
        $r->connect('actor_circle_view_by_circle_tagger_tag', '/circle/@{nickname<' . Nickname::DISPLAY_FMT . '>}/{tag<' . Tag::TAG_SLUG_REGEX . '>}', [CircleController\Circle::class, 'circleByTaggerNicknameAndTag']);

        // View all circles by actor id or nickname
        $r->connect(
            id: 'actor_circles_view_by_actor_id',
            uri_path: '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/circles',
            target: [CircleController\Circles::class, 'collectionsViewByActorId'],
        );
        $r->connect(
            id: 'actor_circles_view_by_nickname',
            uri_path: '/@{nickname<' . Nickname::DISPLAY_FMT . '>}/circles',
            target: [CircleController\Circles::class, 'collectionsViewByActorNickname'],
        );

        $r->connect('actor_circle_view_feed_by_circle_id', '/circle/{circle_id<' . Router::UUID_REGEX . '>}/feed', [CircleController\Circles::class, 'feedByCircleId']);
        // View circle feed by (tagger id or nickname) and tag
        $r->connect('actor_circle_view_feed_by_circle_tagger_id_tag', '/circle/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/{tag<' . Tag::TAG_SLUG_REGEX . '>}/feed', [CircleController\Circles::class, 'feedByTaggerIdAndTag']);
        $r->connect('actor_circle_view_feed_by_circle_tagger_tag', '/circle/@{nickname<' . Nickname::DISPLAY_FMT . '>}/{tag<' . Tag::TAG_SLUG_REGEX . '>}/feed', [CircleController\Circles::class, 'feedByTaggerNicknameAndTag']);

        return Event::next;
    }

    public function onPopulateSettingsTabs(Request $request, string $section, array &$tabs): EventResult
    {
        if ($section === 'profile' && \in_array($request->attributes->get('_route'), ['person_actor_settings', 'group_actor_settings'])) {
            $tabs[] = [
                'title'      => _m('Self tags'),
                'desc'       => _m('Add or remove tags to this actor'),
                'id'         => 'settings-self-tags',
                'controller' => CircleController\SelfTagsSettings::settingsSelfTags($request, Actor::getById((int) $request->attributes->get('actor_id')), 'settings-self-tags-details'),
            ];
        }
        return Event::next;
    }

    /**
     * @param array<string, mixed> $targets
     */
    public function onPostingFillTargetChoices(Request $request, Actor $actor, array &$targets): EventResult
    {
        $circles = $actor->getCircles();
        foreach ($circles as $circle) {
            $tag                = $circle->getTag();
            $targets["#{$tag}"] = $tag;
        }
        return Event::next;
    }

    // Meta Collection -------------------------------------------------------------------

    /**
     * @param array<string, mixed> $vars
     */
    private function getActorIdFromVars(array $vars): int
    {
        $id = $vars['request']->attributes->get('actor_id');
        if ($id) {
            return (int) $id;
        }
        $nick = $vars['request']->attributes->get('nickname');
        $user = LocalUser::getByNickname($nick);
        return $user->getId();
    }

    /**
     * Create a circle, or get the one this actor already has with the same tag
     *
     * @param ?string $description shown along with the circle
     * @param bool    $private     whether only the tagger can see it
     */
    public static function createCircle(Actor|int $tagger_id, string $tag, ?string $description = null, bool $private = false): ActorCircle
    {
        $tagger_id = \is_int($tagger_id) ? $tagger_id : $tagger_id->getId();
        $tag       = Tag::sanitize($tag);
        $circle    = DB::findOneBy(ActorCircle::class, ['tagger' => $tagger_id, 'tag' => $tag], return_null: true);
        if (\is_null($circle)) {
            DB::persist($circle = ActorCircle::create([
                'tagger'      => $tagger_id,
                'tag'         => $tag,
                'description' => $description,
                'private'     => $private,
            ]));
            Cache::delete(Actor::cacheKeys($tagger_id)['circles']);
        }
        return $circle;
    }

    /**
     * @param array<string, mixed> $vars
     */
    protected function createCollection(Actor $owner, array $vars, string $name): void
    {
        $circle    = self::createCircle($owner, $name);
        $tagged_id = $this->getActorIdFromVars($vars);
        if (!\in_array($tagged_id, F\map($circle->getActorTags(db_reference: true), fn (ActorTag $at) => $at->getTagged()))) {
            $this->addToCircle($circle, $tagged_id);
        }
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<int>           $items
     * @param array<mixed>         $collections
     */
    protected function removeItem(Actor $owner, array $vars, array $items, array $collections): bool
    {
        $tagged_id = $this->getActorIdFromVars($vars);
        foreach (DB::findBy(ActorCircle::class, ['id' => $items, 'tagger' => $owner->getId()]) as $circle) {
            DB::removeBy(ActorCircleSubscription::class, ['actor_id' => $tagged_id, 'circle_id' => $circle->getId()]);
            DB::removeBy(ActorTag::class, ['tagger' => $owner->getId(), 'tagged' => $tagged_id, 'tag' => $circle->getTag()]);
            $circle->invalidateCache();
        }
        return true;
    }

    private function addToCircle(ActorCircle $circle, int $tagged_id): void
    {
        DB::persist(ActorCircleSubscription::create(['actor_id' => $tagged_id, 'circle_id' => $circle->getId()]));
        DB::persist(ActorTag::create(['tagger' => $circle->getTagger(), 'tagged' => $tagged_id, 'tag' => $circle->getTag()]));
        $circle->invalidateCache();
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<int>           $items
     * @param array<mixed>         $collections
     */
    protected function addItem(Actor $owner, array $vars, array $items, array $collections): void
    {
        $tagged_id = $this->getActorIdFromVars($vars);
        foreach (DB::findBy(ActorCircle::class, ['id' => $items, 'tagger' => $owner->getId()]) as $circle) {
            $this->addToCircle($circle, $tagged_id);
        }
    }

    /**
     * @see MetaCollectionPlugin->shouldAddToRightPanel
     *
     * @param array<string, mixed> $vars
     */
    protected function shouldAddToRightPanel(Actor $user, array $vars, Request $request): bool
    {
        return \in_array($vars['path'], ['person_actor_view_nickname', 'person_actor_view_id']);
    }

    /**
     * Retrieves an array of Collections owned by an Actor.
     * In this case, Collections of those within Actor's own circle of Actors, aka ActorCircle.
     *
     * Differs from the overwritten method in MetaCollectionsTrait, since retrieved Collections come from the $owner
     * itself, and from every Actor that is a part of its ActorCircle.
     *
     * @param Actor                     $owner    the Actor, and by extension its own circle of Actors
     * @param null|array<string, mixed> $vars     Page vars sent by AppendRightPanelBlock event
     * @param bool                      $ids_only true if only the Collections ids are to be returned
     *
     * @return ($ids_only is true ? int[] : ActorCircle[])
     */
    protected function getCollectionsBy(Actor $owner, ?array $vars = null, bool $ids_only = false): array
    {
        $tagged_id = !\is_null($vars) ? $this->getActorIdFromVars($vars) : null;
        $circles   = \is_null($tagged_id) ? $owner->getCircles() : F\select($owner->getCircles(), function ($x) use ($tagged_id) {
            foreach ($x->getActorTags() as $at) {
                if ($at->getTagged() === $tagged_id) {
                    return true;
                }
            }
            return false;
        });
        return $ids_only ? array_map(fn ($x) => $x->getId(), $circles) : $circles;
    }

    public function onCreateDefaultFeeds(int $actor_id, LocalUser $user, int &$ordering): EventResult
    {
        DB::persist(Feed::create([
            'actor_id' => $actor_id,
            'url'      => Router::url($route = 'actor_circles_view_by_nickname', ['nickname' => $user->getNickname()]),
            'route'    => $route,
            'title'    => _m('Circles'),
            'ordering' => $ordering++,
        ]));
        return Event::next;
    }
}
