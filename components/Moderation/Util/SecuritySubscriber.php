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

namespace Component\Moderation\Util;

use App\Core\Security;
use App\Entity\LocalUser;
use App\Util\Common;
use Component\Moderation\Moderation;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Throwable;

/**
 * Suspended accounts can't log in, in any way, and those already logged in are logged out. For the rest, where they
 * log in and use the site from is kept, for the moderators
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class SecuritySubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            CheckPassportEvent::class => ['checkPassport', -10],
            LoginSuccessEvent::class  => 'loginSuccess',
            // After the firewall, which knows who it is
            KernelEvents::REQUEST => ['request', 0],
        ];
    }

    public function checkPassport(CheckPassportEvent $event): void
    {
        $user = $event->getPassport()->getUser();
        if ($user instanceof LocalUser && Moderation::isSuspended($user->getId())) {
            throw new CustomUserMessageAuthenticationException('This account is suspended.');
        }
    }

    public function loginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof LocalUser) {
            Moderation::recordIp($user->getId(), 'login', force: true);
        }
    }

    public function request(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        try {
            $user = Common::user();
        } catch (Throwable) {
            return; // Not set up yet, such as for what doesn't go through the firewall
        }
        if (!$user instanceof LocalUser) {
            return;
        }
        if (!Moderation::isSuspended($user->getId())) {
            Moderation::recordIp($user->getId(), 'use');
            return;
        }
        if (str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            $event->setResponse(new JsonResponse(['error' => 'This account is suspended.'], 403));
            return;
        }
        $event->setResponse(Security::logout(false) ?? new RedirectResponse('/'));
    }
}
