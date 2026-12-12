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
 * ActivityPub implementation for GNU social
 *
 * @package   GNUsocial
 * @category  ActivityPub
 *
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\ActivityPub\Util;

use ActivityPhp\Type\Core\OrderedCollection;
use ActivityPhp\Type\Core\OrderedCollectionPage;
use App\Core\Router;
use Component\Collection\Util\Controller\CircleController;
use Component\Collection\Util\Controller\FeedController;
use Component\Collection\Util\Controller\OrderedCollection as GSOrderedCollection;
use Plugin\ActivityPub\ActivityPub;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a response in application/ld+json to GSActivity
 *
 * @extends GSOrderedCollection<mixed>
 *
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class OrderedCollectionController extends GSOrderedCollection
{
    protected array $ordered_items = [];
    protected string $route;
    protected array $route_args = [];
    protected int $actor_id;
    protected bool $has_more = false;
    protected ?int $total    = null;

    public static function fromControllerVars(array $vars): array
    {
        $has_more   = $vars['pagination']['has_more'] ?? false;
        $route      = $vars['request']->attributes->get('_route');
        $route_args = array_merge($vars['request']->query->all(), $vars['request']->attributes->get('_route_params'));
        unset($route_args['is_system_path'], $route_args['template'], $route_args['_format'], $route_args['accept'], $route_args['p']);
        if (is_subclass_of($vars['controller'][0], FeedController::class)) {
            $notes = [];
            foreach ($vars['notes'] as $note_replies) {
                $note = $note_replies['note'];
                // The one of old notes has a number, see Note::idFromPublic
                $notes[] = ($note->getIsLocal() ? $note->getUrl() : null) ?? Router::url('note_view', ['note_id' => $note->getUuid()], type: Router::ABSOLUTE_URL);
            }
            $type = self::setupType(route: $route, route_args: $route_args, ordered_items: $notes, has_more: $has_more);
        } elseif (is_subclass_of($vars['controller'][0], CircleController::class)) {
            $actors = [];
            foreach ($vars['actors'] as $actor) {
                $actors[] = Router::url('actor_view_id', ['actor_id' => $actor->getId()], type: Router::ABSOLUTE_URL);
            }
            $type = self::setupType(route: $route, route_args: $route_args, ordered_items: $actors, has_more: $has_more);
        } else {
            $type = self::setupType(route: $route, route_args: $route_args, ordered_items: []);
        }
        return ['type' => $type];
    }

    /**
     * Without a page it's the whole collection, which only has the items if they all fit. Otherwise it's the given page
     *
     * @param bool $has_more whether there's a page after this one
     * @param ?int $total    how many items there are in all the pages, if known
     */
    protected static function setupType(string $route, array $route_args = [], array $ordered_items = [], bool $has_more = false, ?int $total = null): OrderedCollectionPage|OrderedCollection
    {
        $page = max(0, (int) ($route_args['page'] ?? 0));
        unset($route_args['page']);
        $url = fn (?int $page = null) => Router::url($route, \is_null($page) ? $route_args : [...$route_args, 'page' => $page], type: Router::ABSOLUTE_URL);

        $type = $page === 0 ? new OrderedCollection() : new OrderedCollectionPage();
        $type->set('@context', ActivityPub::$activity_streams_two_context);
        $type->set('id', $url($page === 0 ? null : $page));
        if ($page !== 0 || !$has_more) {
            $type->set('items', $ordered_items);
            $type->set('orderedItems', $ordered_items);
        }
        if (!$has_more && $page <= 1) {
            $total ??= \count($ordered_items);
        }
        if (!\is_null($total)) {
            $type->set('totalItems', $total);
        }
        if ($page === 0) {
            $type->set('first', $url(1));
        } else {
            $type->set('partOf', $url());
            if ($has_more) {
                $type->set('next', $url($page + 1));
            }
            if ($page > 1) {
                $type->set('prev', $url($page - 1));
            }
        }
        return $type;
    }

    public function handle(Request $request): array
    {
        $type = self::setupType($this->route, $this->route_args, $this->ordered_items, $this->has_more, $this->total);

        return ['type' => $type];
    }
}
