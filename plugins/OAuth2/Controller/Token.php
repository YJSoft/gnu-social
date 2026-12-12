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
use App\Core\Router;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Plugin\OAuth2\Entity;
use Plugin\OAuth2\OAuth2;
use Plugin\OAuth2\Repository;
use Plugin\OAuth2\Util\Scopes;
use Psr\Http\Message\ResponseFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class Token extends Controller
{
    public function __construct(
        RequestStack $stack,
        private ResponseFactoryInterface $response_factory,
    ) {
        parent::__construct($stack);
    }

    public function __invoke(Request $request)
    {
        // @var \League\OAuth2\Server\AuthorizationServer $server
        $server           = OAuth2::getAuthorizationServer();
        $psr17factory     = new Psr17Factory();
        $psr_http_factory = new PsrHttpFactory($psr17factory, $psr17factory, $psr17factory, $psr17factory);
        if ($request->request->count() === 0 && \is_array($args = json_decode($request->getContent(), true))) {
            $request->request->add($args); // Some applications use JSON for everything
        }
        $psr_request = $psr_http_factory->createRequest($request);

        $http_foundation_factory = new HttpFoundationFactory;
        $server_response         = $this->response_factory->createResponse();

        try {
            return $http_foundation_factory->createResponse($server->respondToAccessTokenRequest($psr_request, $server_response));
        } catch (OAuthServerException $e) {
            return $http_foundation_factory->createResponse($e->generateHttpResponse($server_response));
        }
    }

    /**
     * See RFC 7009
     */
    public function revoke(Request $request): JsonResponse
    {
        $args   = json_decode($request->getContent(), true) ?? $request->request->all();
        $string = fn (string $name): string => \is_string($args[$name] ?? null) ? $args[$name] : '';
        $client = (new Repository\Client)->getClientEntity($string('client_id'));
        $valid  = !\is_null($client) && hash_equals($client->getSecret(), $string('client_secret'));
        $token  = DB::findOneBy(Entity\AccessToken::class, ['id' => $string('token')], return_null: true);
        if (!$valid || (!\is_null($token) && $token->getClientId() !== $client->getId())) {
            return new JsonResponse(['error' => 'unauthorized_client', 'error_description' => 'You are not authorized to revoke this token'], 403);
        }
        if (!\is_null($token)) {
            $token->setRevoked(true);
            DB::persist($token);
            foreach (DB::findBy(Entity\RefreshToken::class, ['access_token_id' => $token->getId()]) as $refresh_token) {
                $refresh_token->setRevoked(true);
                DB::persist($refresh_token);
            }
            DB::flush();
        }
        return new JsonResponse((object) []);
    }

    /**
     * See RFC 8414
     */
    public function metadata(Request $request): JsonResponse
    {
        return new JsonResponse([
            'issuer'                                => Router::url('root', type: Router::ABSOLUTE_URL),
            'authorization_endpoint'                => Router::url('oauth2_authorize', type: Router::ABSOLUTE_URL),
            'token_endpoint'                        => Router::url('oauth2_token', type: Router::ABSOLUTE_URL),
            'revocation_endpoint'                   => Router::url('oauth2_revoke', type: Router::ABSOLUTE_URL),
            'app_registration_endpoint'             => Router::url('oauth2_mastodon_api_apps', type: Router::ABSOLUTE_URL),
            'scopes_supported'                      => Scopes::all(),
            'response_types_supported'              => ['code'],
            'response_modes_supported'              => ['query'],
            'grant_types_supported'                 => ['authorization_code', 'client_credentials', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported'      => ['S256'],
        ]);
    }
}
