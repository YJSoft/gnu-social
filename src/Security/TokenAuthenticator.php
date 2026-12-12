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

namespace App\Security;

use App\Core\Event;
use App\Entity\LocalUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Who an application acts on behalf of, when it uses the API. Plugins provide the tokens
 *
 * Without one, or with one that's not valid, it's the same as not being logged in. What the API allows in that case is up
 * to each of its methods
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class TokenAuthenticator extends AbstractAuthenticator
{
    public function supports(Request $request): bool
    {
        if (preg_match('/^Bearer\s+(\S+)$/Di', $request->headers->get('Authorization') ?? '', $matches) !== 1) {
            return false;
        }
        /** @var ?LocalUser $user */
        $user = null;
        Event::handle('AuthenticateToken', [$matches[1], $request, &$user]);
        $request->attributes->set('_token_user', $user);
        return $user instanceof LocalUser;
    }

    public function authenticate(Request $request): Passport
    {
        $user = $request->attributes->get('_token_user');
        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), fn () => $user));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return null;
    }
}
