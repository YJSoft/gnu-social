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

use App\Core\Log;
use App\Util\Exception\ClientException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Lets applications that run in a browser, from another site, use the API
 *
 * None of these accept cookies, so it doesn't let other sites act on behalf of who's logged in here
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class CrossOrigin implements EventSubscriberInterface
{
    private const PATHS = '%^/(?:api/|oauth/(?:token|revoke)$|nodeinfo/|\.well-known/)%D';

    private static function applies(Request $request): bool
    {
        return preg_match(self::PATHS, $request->getPathInfo()) === 1;
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && $event->getRequest()->getMethod() === 'OPTIONS' && self::applies($event->getRequest())) {
            $event->setResponse(new Response(status: Response::HTTP_NO_CONTENT));
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $e      = $event->getThrowable();
        $status = match (true) {
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            $e instanceof ClientException        => $e->getCode(),
            default                              => 500,
        };
        if ($status >= 400 && $status < 500) {
            $message = $status === 404 && !$e instanceof ClientException ? 'Record not found' : $e->getMessage();
        } else {
            Log::critical('Uncaught exception in the API: ' . $e->getMessage(), ['exception' => $e]);
            $status  = 500;
            $message = 'Something went wrong on our end';
        }
        $event->setResponse(new JsonResponse(['error' => $message], $status));
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !self::applies($event->getRequest())) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $headers->set('Access-Control-Allow-Origin', '*');
        $headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
        $headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, Idempotency-Key');
        $headers->set('Access-Control-Expose-Headers', 'Link');
        $headers->set('Access-Control-Max-Age', '86400');
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST   => ['onRequest', 300],
            KernelEvents::EXCEPTION => ['onException', 300],
            KernelEvents::RESPONSE  => 'onResponse',
        ];
    }
}
