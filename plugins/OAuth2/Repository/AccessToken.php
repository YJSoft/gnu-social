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
 * OAuth2 implementation for GNU social
 *
 * @package   OAuth2
 * @category  API
 *
 * @author    Diogo Peralta Cordeiro <mail@diogo.site>
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2022 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\OAuth2\Repository;

use App\Core\DB;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Plugin\OAuth2\Entity;

class AccessToken implements AccessTokenRepositoryInterface
{
    /**
     * @throws \App\Util\Exception\DuplicateFoundException
     * @throws \App\Util\Exception\NotFoundException
     */
    public function getAccessTokenEntity(string $identifier): Entity\AccessToken
    {
        return DB::findOneBy(Entity\AccessToken::class, ['id' => $identifier]);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        DB::persist($accessTokenEntity);
        DB::flush();
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $token = DB::findOneBy(Entity\AccessToken::class, ['id' => $tokenId], return_null: true);
        $token?->setRevoked(true);
        DB::flush();
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return DB::findOneBy(Entity\AccessToken::class, ['id' => $tokenId], return_null: true)?->getRevoked() ?? true;
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): Entity\AccessToken
    {
        $accessToken = Entity\AccessToken::create(['token_scopes' => '', 'revoked' => false]);
        $accessToken->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $accessToken->addScope($scope);
        }
        if (!\is_null($userIdentifier)) {
            $accessToken->setUserIdentifier($userIdentifier);
        }
        return $accessToken;
    }
}
