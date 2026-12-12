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
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Util\Common;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Plugin\OAuth2\OAuth2;
use Plugin\OAuth2\Util\Scopes;
use Psr\Http\Message\ResponseFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class Authorize extends Controller
{
    public function __construct(
        RequestStack $stack,
        private ResponseFactoryInterface $response_factory,
    ) {
        parent::__construct($stack);
    }

    public function handle(Request $request)
    {
        // @var \League\OAuth2\Server\AuthorizationServer $server
        $server                = OAuth2::getAuthorizationServer();
        $response              = $this->response_factory->createResponse();
        $httpFoundationFactory = new HttpFoundationFactory;

        try {
            // Validate the HTTP request and return an AuthorizationRequest object.
            $psr17Factory   = new Psr17Factory();
            $psrHttpFactory = new PsrHttpFactory($psr17Factory, $psr17Factory, $psr17Factory, $psr17Factory);
            $authRequest    = $server->validateAuthorizationRequest($psrHttpFactory->createRequest($request));
            /** @var \Plugin\OAuth2\Entity\Client $client */
            $client = $authRequest->getClient();
            $scopes = array_map(fn (ScopeEntityInterface $scope) => $scope->getIdentifier(), $authRequest->getScopes());
            foreach ($scopes as $scope) {
                if (!Scopes::include(Scopes::split($client->getScopes()), $scope)) {
                    throw OAuthServerException::invalidScope($scope, $authRequest->getRedirectUri());
                }
            }

            $user = Common::ensureLoggedIn($request);

            $form = Form::create([
                ['allow_application', SubmitType::class, ['label' => _m('Allow')]],
                ['deny_application', SubmitType::class, ['label' => _m('Deny'), 'attr' => ['class' => 'danger']]],
            ], form_options: ['action' => $request->getRequestUri()]);
            $form->handleRequest($request);
            $redirect_uri = $authRequest->getRedirectUri() ?? $client->getRedirectUri()[0];
            if (!$form->isSubmitted() || !$form->isValid()) {
                $parts = parse_url($redirect_uri);
                return [
                    '_template' => 'oauth2/authorize.html.twig',
                    'client'    => $client,
                    'host'      => \in_array($parts['scheme'] ?? null, ['http', 'https']) ? $parts['host'] : null,
                    'scopes'    => Scopes::describe($scopes),
                    'actor'     => $user->getActor(),
                    'form'      => $form->createView(),
                    '_headers'  => [
                        // Browsers also check where the answer to a form redirects to
                        'Content-Security-Policy' => "default-src 'self' 'unsafe-inline'; frame-ancestors 'none'; form-action 'self' " . self::cspSource($redirect_uri) . "; style-src 'self' 'unsafe-inline'; img-src * blob: data:;",
                        'X-Frame-Options'         => 'DENY',
                        'Referrer-Policy'         => 'no-referrer',
                    ],
                ];
            }

            $authRequest->setUser(
                new class($user->getId()) implements UserEntityInterface {
                    public function __construct(private int $id)
                    {
                    }

                    public function getIdentifier(): string
                    {
                        return (string) $this->id;
                    }
                },
            );
            // For what doesn't depend on which button it was, it's better not to allow it
            /** @var \Symfony\Component\Form\SubmitButton $allow */
            $allow = $form->get('allow_application');
            $authRequest->setAuthorizationApproved($allow->isClicked());

            $response = $httpFoundationFactory->createResponse($server->completeAuthorizationRequest($authRequest, $response));
            if (str_starts_with($redirect_uri, 'urn:')) {
                // There's nowhere to go to, so it has to be copied by hand
                parse_str(explode('?', $response->headers->get('Location') ?? '', 2)[1] ?? '', $result);
                return ['_template' => 'oauth2/code.html.twig', 'client' => $client, 'code' => $result['code'] ?? null, '_headers' => ['Referrer-Policy' => 'no-referrer']];
            }
            return $response;
        } catch (OAuthServerException $exception) {
            return $httpFoundationFactory->createResponse($exception->generateHttpResponse($response));
        }
    }

    /**
     * What a redirect URI is in a Content-Security-Policy. It's been validated, but not for what has a meaning there
     */
    private static function cspSource(string $uri): string
    {
        $parts = parse_url($uri);
        if (!\in_array($parts['scheme'] ?? null, ['http', 'https'])) {
            return preg_match('/^[a-z][a-z0-9+.\-]*:/i', $uri, $matches) === 1 ? $matches[0] : '';
        }
        $source = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '');
        return preg_match('%^https?://[\w.\-\[\]:]+$%D', $source) === 1 ? $source : '';
    }
}
