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
 * @category  API
 *
 * @author    Diogo Peralta Cordeiro <mail@diogo.site>
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2022 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\OAuth2;

use App\Core\DB;
use App\Core\Event;
use App\Core\Modules\Plugin;
use App\Core\Router;
use App\Entity\LocalUser;
use App\Util\Common;
use DateInterval;
use DateTime;
use EventResult;
use Exception;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\ClientCredentialsGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use Plugin\OAuth2\Controller as C;
use Plugin\OAuth2\Util\ExpandedBearerTokenResponse;
use Symfony\Component\HttpFoundation\Request;
use XRD\Element\Link as XRDLink;

/**
 * Adds OAuth2 support to GNU social when enabled
 *
 * @copyright 2022 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class OAuth2 extends Plugin
{
    public const OAUTH_REQUEST_TOKEN_REL                     = 'http://apinamespace.org/oauth/request_token';
    public const OAUTH_ACCESS_TOKEN_REL                      = 'http://apinamespace.org/oauth/access_token';
    public const OAUTH_AUTHORIZE_REL                         = 'http://apinamespace.org/oauth/authorize';
    /** Where the token that a request to the API was made with is */
    public const TOKEN_ATTRIBUTE = '_oauth2_token';

    /** The applications of Mastodon expect them to be valid until they're revoked */
    public const TOKEN_YEARS = 10;

    private static ?AuthorizationServer $authorization_server = null;

    public static function version(): string
    {
        return '3.0.0';
    }

    /**
     * Only created when it's needed, so a missing key doesn't affect the rest of the site
     *
     * @throws Exception
     */
    public static function getAuthorizationServer(): AuthorizationServer
    {
        if (!\is_null(self::$authorization_server)) {
            return self::$authorization_server;
        }

        self::$authorization_server = new AuthorizationServer(
            new Repository\Client,
            new Repository\AccessToken,
            new Repository\Scope,
            privateKey: new CryptKey(keyPath: Common::config('oauth2', 'private_key'), passPhrase: Common::config('oauth2', 'private_key_password')),
            encryptionKey: Common::config('oauth2', 'encryption_key') ?? hash_hmac('sha256', 'oauth2-encryption-key', $_ENV['APP_SECRET']),
            responseType: new ExpandedBearerTokenResponse(),
        );

        self::$authorization_server->setDefaultScope('read');
        $validity = new DateInterval('P' . self::TOKEN_YEARS . 'Y');
        $refresh  = new RefreshTokenGrant(new Repository\RefreshToken);
        $refresh->setRefreshTokenTTL($validity);
        self::$authorization_server->enableGrantType(
            $code = new AuthCodeGrant(
                new Repository\AuthCode,
                new Repository\RefreshToken,
                new DateInterval('PT10M'), // How long authorization codes are valid for
            ),
            $validity,
        );
        $code->setRefreshTokenTTL($validity);
        self::$authorization_server->enableGrantType($refresh, $validity);
        self::$authorization_server->enableGrantType(new ClientCredentialsGrant(), $validity); // On behalf of no one
        return self::$authorization_server;
    }

    /**
     * This code executes when GNU social creates the page routing, and we hook
     * on this event to add our Inbox and Outbox handler for ActivityPub.
     *
     * @param Router $r the router that was initialized
     */
    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('oauth2_mastodon_api_apps', '/api/v1/apps', C\Client::class, ['http-methods' => ['POST']]);
        $r->connect('oauth2_client', '/oauth/client', C\Client::class, ['http-methods' => ['POST']]);
        $r->connect('oauth2_authorize', '/oauth/authorize', C\Authorize::class);
        $r->connect('oauth2_token', '/oauth/token', C\Token::class);
        $r->connect('oauth2_revoke', '/oauth/revoke', [C\Token::class, 'revoke'], ['http-methods' => ['POST']]);
        $r->connect('oauth2_metadata', '/.well-known/oauth-authorization-server', [C\Token::class, 'metadata']);
        $r->connect('oauth2_mastodon_api_verify_app', '/api/v1/apps/verify_credentials', [C\Client::class, 'verifyCredentials'], ['http-methods' => ['GET']]);
        $r->connect('oauth2_application_new', '/settings/applications/new', [C\Applications::class, 'create']);
        $r->connect('oauth2_application_edit', '/settings/applications/{id<[0-9a-f]+>}', [C\Applications::class, 'edit']);
        $r->connect('oauth2_application_revoke', '/settings/applications/{id<[0-9a-f]+>}/revoke', [C\Applications::class, 'revoke']);
        return Event::next;
    }

    /**
     * Who the token in a request to the API belongs to
     */
    public function onAuthenticateToken(string $id, Request $request, ?LocalUser &$user): EventResult
    {
        $token = DB::findOneBy(Entity\AccessToken::class, ['id' => $id], return_null: true);
        if (\is_null($token) || $token->getRevoked() || $token->getExpiry() < new DateTime()
            || \is_null((new Repository\Client)->getClientEntity($token->getClientId()))) {
            return Event::next;
        }
        $request->attributes->set(self::TOKEN_ATTRIBUTE, $token);
        $user = \is_null($token->getUserId()) ? null : DB::findOneBy(LocalUser::class, ['id' => $token->getUserId()], return_null: true);
        return Event::stop;
    }

    /**
     * @param SettingsTabsType $tabs
     */
    public function onPopulateSettingsTabs(Request $request, string $section, array &$tabs): EventResult
    {
        if ($section === 'api') {
            $tabs[] = [
                'title'      => 'Your applications',
                'desc'       => 'Create applications that use the API of this site, compatible with the one of Mastodon',
                'id'         => 'settings-oauth2-applications',
                'controller' => C\Applications::owned(),
            ];
            $tabs[] = [
                'title'      => 'Authorized applications',
                'desc'       => 'See and remove the applications that have access to your account',
                'id'         => 'settings-oauth2-authorized',
                'controller' => C\Applications::authorized(),
            ];
        }
        return Event::next;
    }

    public function onEndHostMetaLinks(array &$links): EventResult
    {
        $links[] = new XRDLink(self::OAUTH_REQUEST_TOKEN_REL, Router::url('oauth2_client', type: Router::ABSOLUTE_URL));
        $links[] = new XRDLink(self::OAUTH_AUTHORIZE_REL, Router::url('oauth2_authorize', type: Router::ABSOLUTE_URL));
        $links[] = new XRDLink(self::OAUTH_ACCESS_TOKEN_REL, Router::url('oauth2_token', type: Router::ABSOLUTE_URL));
        return Event::next;
    }
}
