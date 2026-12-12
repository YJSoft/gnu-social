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

namespace Plugin\OAuth2\Controller;

use App\Core\Controller;
use App\Core\DB;
use function App\Core\I18n\_m;
use App\Core\Log;
use App\Util\Exception\ClientException;
use App\Util\Exception\ServerException;
use Exception;
use Plugin\OAuth2\Entity;
use Plugin\OAuth2\OAuth2;
use Plugin\OAuth2\Util\Scopes;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Client Management Endpoint
 *
 * @copyright 2022 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Client extends Controller
{
    /**
     * @throws ClientException
     * @throws Exception
     * @throws ServerException
     */
    public function onPost(Request $request): JsonResponse
    {
        Log::debug('OAuth2 Apps: Received a POST request.');
        $args = json_decode($request->getContent(), true);

        if (!\is_array($args)) {
            // The Mastodon API also accepts forms
            $args = $request->request->all();
        }
        $data = Entity\Client::validate($args['client_name'] ?? null, $args['redirect_uris'] ?? null, $args['scopes'] ?? 'read', $args['website'] ?? null, $invalid);
        if (\is_null($data)) {
            throw new ClientException(_m('Invalid or missing parameter: {field}', ['{field}' => $invalid]), code: 422);
        }
        $client = Entity\Client::register($data);
        DB::flush();

        Log::debug('OAuth2 Apps: Created App: ', [$client->getIdentifier()]);

        $app_response = [
            ...self::describe($client),
            // It used to be just one, but more are accepted separated by lines
            'redirect_uri'             => implode("\n", $client->getRedirectUri()),
            'client_id'                => $client->getIdentifier(),
            'client_secret'            => $client->getSecret(),
            'client_secret_expires_at' => 0,
        ];

        // Success
        return new JsonResponse($app_response, status: 200, headers: ['Content-Type' => 'application/json; charset=utf-8']);
    }

    private static function describe(Entity\Client $client): array
    {
        return [
            'id'            => $client->getIdentifier(), // We have no identifier other than the public one
            'name'          => $client->getName(),
            'website'       => $client->getWebsite(),
            'scopes'        => Scopes::split($client->getScopes()),
            'redirect_uris' => $client->getRedirectUri(),
            'vapid_key'     => '',
        ];
    }

    /**
     * The application that a token belongs to
     */
    public function verifyCredentials(Request $request): JsonResponse
    {
        $token  = $request->attributes->get(OAuth2::TOKEN_ATTRIBUTE);
        $client = $token instanceof Entity\AccessToken ? $token->getClient() : null;
        return $client instanceof Entity\Client
            ? new JsonResponse(self::describe($client))
            : new JsonResponse(['error' => 'The access token is invalid'], 401);
    }
}
