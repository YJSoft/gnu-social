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
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\ServerException;
use Exception;
use Plugin\OAuth2\Entity;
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
        Log::debug('OAuth2 Apps: Request content: ', [$body = $request->getContent()]);
        $args = json_decode($body, true);

        if (!\is_array($args)) {
            // The Mastodon API also accepts forms
            $args = $request->request->all();
        }
        $invalid = fn (string $field) => new ClientException(_m('Invalid or missing parameter: {field}', ['{field}' => $field]), code: 422);

        // Space separated
        $redirect_uris = $args['redirect_uris'] ?? null;
        $redirect_uris = \is_array($redirect_uris) ? array_values($redirect_uris) : preg_split('/\s+/', \is_string($redirect_uris) ? $redirect_uris : '', flags: \PREG_SPLIT_NO_EMPTY);
        if ($redirect_uris === []) {
            throw $invalid('redirect_uris');
        }
        foreach ($redirect_uris as $uri) {
            // Applications may use their own schemes, but not the ones a browser would execute. Fragments are forbidden by RFC 6749
            if (!\is_string($uri) || preg_match('/^([a-z][a-z0-9+.\-]*):[^\s#]+$/iD', $uri, $matches) !== 1 || \in_array(mb_strtolower($matches[1]), ['javascript', 'data', 'vbscript', 'file', 'blob', 'about'])) {
                throw $invalid('redirect_uris');
            }
        }

        $client_name = $args['client_name'] ?? null;
        if (!\is_string($client_name) || ($client_name = trim($client_name)) === '' || mb_strlen($client_name) > 191) {
            throw $invalid('client_name');
        }

        $scopes = $args['scopes'] ?? 'read';
        if (!\is_string($scopes) || preg_match('/^[a-z_:]+( [a-z_:]+)*$/D', $scopes) !== 1) {
            throw $invalid('scopes');
        }

        $website = ($args['website'] ?? null) ?: null;
        if (!\is_null($website) && (!\is_string($website) || !Common::isValidHttpUrl($website))) {
            throw $invalid('website');
        }

        $identifier = hash('md5', random_bytes(16));
        // Random string Length should be between 43 and 128, thus 57
        $secret = hash('sha256', random_bytes(57));

        $client = Entity\Client::create([
            'id'              => $identifier,
            'secret'          => $secret,
            'active'          => true,
            'plain_pcke'      => false,
            'is_confidential' => true,
            'redirect_uris'   => implode(' ', $redirect_uris),
            'grants'          => 'client_credentials',
            'scopes'          => $scopes,
            'client_name'     => $client_name,
            'website'         => $website,
        ]);
        DB::persist($client);
        DB::flush();

        Log::debug('OAuth2 Apps: Created App: ', [$client->getIdentifier()]);

        $app_response = [
            'id'            => $client->getIdentifier(), // We have no identifier other than the public one
            'name'          => $client->getName(),
            'website'       => $client->getWebsite(),
            'redirect_uri'  => $client->getRedirectUri()[0],
            'redirect_uris' => $client->getRedirectUri(),
            'client_id'     => $client->getIdentifier(),
            'client_secret' => $client->getSecret(),
        ];

        // Success
        return new JsonResponse($app_response, status: 200, headers: ['Content-Type' => 'application/json; charset=utf-8']);
    }
}
