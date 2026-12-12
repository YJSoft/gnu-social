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

namespace Plugin\OAuth2\Util;

/**
 * What applications can be allowed to do. These are the ones of Mastodon, so that its applications can be used
 *
 * @see https://docs.joinmastodon.org/api/oauth-scopes/
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Scopes
{
    /**
     * Those that are used, or may be requested along with them
     */
    private const DETAILED = [
        'read'  => ['accounts', 'blocks', 'bookmarks', 'collections', 'favourites', 'filters', 'follows', 'lists', 'mutes', 'notifications', 'search', 'statuses'],
        'write' => ['accounts', 'blocks', 'bookmarks', 'collections', 'conversations', 'favourites', 'filters', 'follows', 'lists', 'media', 'mutes', 'notifications', 'reports', 'statuses'],
    ];

    private const FOLLOW = ['read:blocks', 'write:blocks', 'read:follows', 'write:follows', 'read:mutes', 'write:mutes'];

    /**
     * For the people that have to decide about it. The details are included in these
     *
     * @return array<string, string>
     */
    public static function main(): array
    {
        return [
            'read'    => 'See everything in your account, such as your timeline, notifications and notes',
            'write'   => 'Act on your behalf, such as publishing and deleting notes, and changing your profile',
            'follow'  => 'See and change who you are subscribed to',
            'push'    => 'Receive your push notifications',
            'profile' => 'See only who you are',
        ];
    }

    /**
     * @return string[]
     */
    public static function all(): array
    {
        $all = [...array_keys(self::main()), 'basic', 'email']; // The last ones were used before
        foreach (self::DETAILED as $scope => $details) {
            array_push($all, ...array_map(fn (string $detail) => "{$scope}:{$detail}", $details));
        }
        return $all;
    }

    /**
     * @return string[]
     */
    public static function split(?string $scopes): array
    {
        return array_values(array_unique(preg_split('/\s+/', $scopes ?? '', flags: \PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * Whether someone with these $scopes can do what needs $scope
     *
     * @param string[] $scopes
     */
    public static function include(array $scopes, string $scope): bool
    {
        return \in_array($scope, $scopes)
            || \in_array(explode(':', $scope)[0], $scopes)
            || (\in_array('follow', $scopes) && \in_array($scope, self::FOLLOW));
    }

    /**
     * What's shown when asking for permission
     *
     * @param string[] $scopes
     *
     * @return array<string, string> scope to description
     */
    public static function describe(array $scopes): array
    {
        $result = [];
        foreach ($scopes as $scope) {
            $result[$scope] = self::main()[$scope] ?? match (explode(':', $scope)[0]) {
                'read'  => 'See only this part of your account',
                'write' => 'Change only this part of your account',
                default => 'See only who you are',
            };
        }
        return $result;
    }
}
