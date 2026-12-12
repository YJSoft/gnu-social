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

namespace Plugin\MastodonApi;

use App\Core\Event;
use App\Core\Modules\Plugin;
use App\Core\Router;
use EventResult;
use Plugin\MastodonApi\Controller\Accounts;
use Plugin\MastodonApi\Controller\Api;
use Plugin\MastodonApi\Controller\Instance;
use Plugin\MastodonApi\Controller\Media;
use Plugin\MastodonApi\Controller\Notifications;
use Plugin\MastodonApi\Controller\Statuses;
use Plugin\MastodonApi\Controller\Timelines;

/**
 * The client API of Mastodon, so that its applications can be used with this site
 *
 * Only for what GNU social also has. What it doesn't have answers as Mastodon does when there's nothing, if applications ask
 * for it on their own, or otherwise as any other address that doesn't exist. Tokens come from the OAuth2 plugin
 *
 * @see https://docs.joinmastodon.org/methods/
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class MastodonApi extends Plugin
{
    /**
     * For what can be used without being logged in
     */
    public const ANYONE = null;

    private const ID = '{id<\d{1,20}>}';

    public static function version(): string
    {
        return '1.0.0';
    }

    /**
     * Methods and path to what handles it, and the scope needed
     */
    private const ROUTES = [
        // Instance
        ['GET', 'v1/instance', [Instance::class, 'v1'], self::ANYONE],
        ['GET', 'v2/instance', [Instance::class, 'v2'], self::ANYONE],
        ['GET', 'v1/custom_emojis', [Instance::class, 'customEmojis'], self::ANYONE],
        ['GET', 'v1/preferences', [Instance::class, 'preferences'], 'read:accounts'],
        // Accounts
        ['GET', 'v1/accounts/verify_credentials', [Accounts::class, 'verifyCredentials'], 'profile|read:accounts'],
        ['PATCH', 'v1/accounts/update_credentials', [Accounts::class, 'updateCredentials'], 'write:accounts'],
        ['GET', 'v1/accounts/relationships', [Accounts::class, 'relationships'], 'read:follows'],
        ['GET', 'v1/accounts/search', [Accounts::class, 'search'], 'read:accounts'],
        ['GET', 'v1/accounts/lookup', [Accounts::class, 'lookup'], self::ANYONE],
        ['GET', 'v1/accounts/' . self::ID, [Accounts::class, 'show'], self::ANYONE],
        ['GET', 'v1/accounts/' . self::ID . '/statuses', [Accounts::class, 'statuses'], self::ANYONE],
        ['GET', 'v1/accounts/' . self::ID . '/followers', [Accounts::class, 'followers'], self::ANYONE],
        ['GET', 'v1/accounts/' . self::ID . '/following', [Accounts::class, 'following'], self::ANYONE],
        ['POST', 'v1/accounts/' . self::ID . '/follow', [Accounts::class, 'follow'], 'write:follows'],
        ['POST', 'v1/accounts/' . self::ID . '/unfollow', [Accounts::class, 'unfollow'], 'write:follows'],
        // Timelines
        ['GET', 'v1/timelines/home', [Timelines::class, 'home'], 'read:statuses'],
        ['GET', 'v1/timelines/public', [Timelines::class, 'public'], self::ANYONE],
        ['GET', 'v1/timelines/tag/{tag}', [Timelines::class, 'tag'], self::ANYONE],
        ['GET', 'v1/favourites', [Timelines::class, 'favourites'], 'read:favourites'],
        ['GET', 'v2/search', [Timelines::class, 'search'], 'read:search'],
        // Statuses
        ['POST', 'v1/statuses', [Statuses::class, 'create'], 'write:statuses'],
        ['GET', 'v1/statuses/' . self::ID, [Statuses::class, 'show'], self::ANYONE],
        ['DELETE', 'v1/statuses/' . self::ID, [Statuses::class, 'delete'], 'write:statuses'],
        ['GET', 'v1/statuses/' . self::ID . '/context', [Statuses::class, 'context'], self::ANYONE],
        ['GET', 'v1/statuses/' . self::ID . '/source', [Statuses::class, 'source'], 'read:statuses'],
        ['GET', 'v1/statuses/' . self::ID . '/favourited_by', [Statuses::class, 'favouritedBy'], self::ANYONE],
        ['GET', 'v1/statuses/' . self::ID . '/reblogged_by', [Statuses::class, 'rebloggedBy'], self::ANYONE],
        ['POST', 'v1/statuses/' . self::ID . '/favourite', [Statuses::class, 'favourite'], 'write:favourites'],
        ['POST', 'v1/statuses/' . self::ID . '/unfavourite', [Statuses::class, 'unfavourite'], 'write:favourites'],
        ['POST', 'v1/statuses/' . self::ID . '/reblog', [Statuses::class, 'reblog'], 'write:statuses'],
        ['POST', 'v1/statuses/' . self::ID . '/unreblog', [Statuses::class, 'unreblog'], 'write:statuses'],
        ['GET', 'v1/polls/' . self::ID, [Statuses::class, 'poll'], self::ANYONE],
        ['POST', 'v1/polls/' . self::ID . '/votes', [Statuses::class, 'vote'], 'write:statuses'],
        // Attachments
        ['POST', 'v1/media', [Media::class, 'upload'], 'write:media'],
        ['POST', 'v2/media', [Media::class, 'upload'], 'write:media'],
        ['GET', 'v1/media/' . self::ID, [Media::class, 'show'], 'write:media'],
        ['PUT', 'v1/media/' . self::ID, [Media::class, 'update'], 'write:media'],
        // Notifications
        ['GET', 'v1/notifications', [Notifications::class, 'list'], 'read:notifications'],
        ['GET', 'v1/notifications/' . self::ID, [Notifications::class, 'show'], 'read:notifications'],
        ['POST', 'v1/notifications/clear', [Notifications::class, 'clear'], 'write:notifications'],
        ['POST', 'v1/notifications/' . self::ID . '/dismiss', [Notifications::class, 'dismiss'], 'write:notifications'],
        ['GET', 'v1/markers', [Notifications::class, 'markers'], 'read:statuses'],
        ['POST', 'v1/markers', [Notifications::class, 'saveMarkers'], 'write:statuses'],
    ];

    /**
     * Applications ask for these by themselves, and there's never anything in them
     */
    private const EMPTY = [
        ''               => ['v1/instance/rules', 'v1/instance/peers', 'v1/trends', 'v1/trends/tags', 'v1/trends/statuses', 'v1/trends/links', 'v1/directory', 'v1/accounts/' . self::ID . '/featured_tags', 'v1/instance/translation_languages'],
        'read:accounts'  => ['v1/announcements', 'v1/endorsements', 'v1/suggestions', 'v2/suggestions', 'v1/accounts/familiar_followers', 'v1/accounts/' . self::ID . '/lists', 'v1/featured_tags', 'v1/profile/featured_tags'],
        'read:statuses'  => ['v1/scheduled_statuses', 'v1/conversations'],
        'read:bookmarks' => ['v1/bookmarks'],
        'read:filters'   => ['v1/filters', 'v2/filters'],
        'read:lists'     => ['v1/lists'],
        'read:blocks'    => ['v1/blocks', 'v1/domain_blocks'],
        'read:mutes'     => ['v1/mutes'],
        'read:follows'   => ['v1/follow_requests', 'v1/followed_tags'],
    ];

    public function onAddRoute(Router $r): EventResult
    {
        $connect = fn (string $method, string $path, array $handler, ?string $scope) => $r->connect(
            'mastodon_api_' . mb_strtolower($method) . '_' . trim(preg_replace('/\W+/', '_', preg_replace('/<.*?>/', '', $path)), '_'),
            "/api/{$path}",
            [Api::class, 'handle'],
            ['http-methods' => [$method], 'format' => 'json', 'defaults' => ['_api_handler' => $handler, '_api_scope' => $scope]],
        );
        foreach (self::ROUTES as [$method, $path, $handler, $scope]) {
            $connect($method, $path, $handler, $scope);
        }
        foreach (self::EMPTY as $scope => $paths) {
            foreach ($paths as $path) {
                $connect('GET', $path, [Instance::class, 'nothing'], $scope ?: self::ANYONE);
            }
        }
        return Event::next;
    }
}
