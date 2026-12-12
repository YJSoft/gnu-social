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
 * Base class for controllers
 *
 * @package  GNUsocial
 * @category Controller
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace App\Core;

use function App\Core\I18n\_m;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\BugFoundException;
use App\Util\Exception\ClientException;
use App\Util\Exception\NotFoundException;
use App\Util\Exception\NotImplementedException;
use App\Util\Exception\RedirectException;
use App\Util\Exception\ServerException;
use Component\Collection\Util\Controller\FeedController;
use Exception;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidatorException;
use Throwable;

/**
 * @method ?int    int(string $param, ?\Throwable $throw = null)
 * @method ?bool   bool(string $param, ?\Throwable $throw = null)
 * @method ?string string(string $param, ?\Throwable $throw = null)
 * @method ?string params(string $param)
 * @method mixed   handle(Request $request, mixed ...$extra)
 *
 * @return array
 */
abstract class Controller extends AbstractController implements EventSubscriberInterface
{
    private array $vars         = [];
    protected ?Request $request = null;

    public function __construct(RequestStack $requestStack)
    {
        $this->request = $requestStack->getCurrentRequest();
    }

    /**
     * Entry point for controllers routed to as a class, rather than a method. Calls the method for the
     * HTTP method of the request (like onGet or onPost), or `handle`, with the route parameters as arguments
     */
    public function __invoke(Request $request)
    {
        $class      = static::class;
        $method     = 'on' . ucfirst(mb_strtolower($request->getMethod()));
        $attributes = array_diff_key($request->attributes->get('_route_params'), array_flip(['_format', '_fragment', '_locale', 'template', 'accept', 'is_system_path']));
        if (method_exists($class, $method)) {
            return $this->{$method}($request, ...$attributes);
        }

        return $this->handle($request, ...$attributes);
    }

    public function handle(Request $request)
    {
        $class  = static::class;
        $method = 'on' . ucfirst(mb_strtolower($request->getMethod()));
        if (method_exists($class, $method)) {
            return $this->{$method}($request);
        }

        throw new ClientException(_m('Method not allowed.'), 405);
    }

    /**
     * Redirect users to where they came from (the `from` parameter) after performing some action,
     * or to the instance root if we don't know. Prevents open redirects
     *
     * @param null|int $note_id Note to scroll to
     *
     * @throws ClientException
     * @throws RedirectException
     */
    protected function redirectBack(?int $note_id = null): never
    {
        if (\is_null($from = $this->string('from'))) {
            throw new RedirectException('root');
        }
        if (Router::isAbsolute($from)) {
            Log::warning('Actor ' . (Common::user()?->getId() ?? '(not logged in)') . " attempted to get redirected to another host, or the URL was invalid ({$from})");
            throw new ClientException(_m('Can not redirect to outside the website from here'), 400); // 400 Bad request (deceptive)
        }
        if (!\is_null($note_id)) {
            $from = explode('#', $from, 2)[0] . '#note-anchor-' . Note::uuidFromId($note_id);
        }
        throw new RedirectException(url: $from);
    }

    /**
     * Symfony event when it's searching for which controller to use
     */
    public function onKernelController(ControllerEvent $event): ControllerEvent
    {
        $controller = $event->getController();
        $request    = $event->getRequest();

        $this->request = $request;
        if (\is_array($controller) && $controller[0] instanceof self) {
            $controller[0]->request = $request; // The same instance might be handling various requests
        }

        $this->vars = ['controller' => $controller, 'request' => $request];
        $user       = Common::user();
        if ($user !== null) {
            $this->vars['current_actor'] = $user->getActor();
        }

        if ($user === null && Common::config('site', 'private')) {
            $route = $request->attributes->get('_route') ?? '';
            if (!str_starts_with($route, 'security_') && !str_starts_with($route, 'doc_')) {
                if ($request->getMethod() === 'GET' && \in_array('text/html', $request->getAcceptableContentTypes())) {
                    throw new RedirectException('security_login', ['next' => $request->getRequestUri()]);
                }
                throw new ClientException(_m('This site is private.'), 403);
            }
        }

        $event->stopPropagation();
        return $event;
    }

    /**
     * Symfony event when the controller result is not a Response object
     *
     * @throws ClientException
     * @throws ServerException
     */
    public function onKernelView(ViewEvent $event): ViewEvent
    {
        $request  = $event->getRequest();
        $response = $event->getControllerResult();
        if (!\is_array($response)) {
            // This means it's not one of our custom format responses, nothing to do
            // @codeCoverageIgnoreStart
            return $event;
            // @codeCoverageIgnoreEnd
        }

        $this->vars = array_merge_recursive($this->vars, $response);

        $template = $this->vars['_template'] ?? null;
        Event::handle('OverrideTemplate', [$this->vars, &$template]); // Allow plugins to replace the template used for anything
        unset($this->vars['_template'], $response['_template']);

        $extra_headers = $this->vars['_headers'] ?? [];
        unset($this->vars['_headers'], $response['_headers']);

        $redirect = $this->vars['_redirect'] ?? false;
        $status   = $this->vars['_status'] ?? null;
        unset($this->vars['_status'], $response['_status']);

        $controller = $this->vars['controller'];
        if (\is_array($controller)) {
            $controller = $controller[0];
        }
        if (is_subclass_of($controller, FeedController::class)) {
            // Apply the scope of the notes, filter and format them
            $this->vars = $controller->postProcess($this->vars); // @phpstan-ignore-line
        }

        // Respond in the most preferred acceptable content type
        $route              = $request->attributes->get('_route');
        $accept             = $request->getAcceptableContentTypes() ?: ['text/html']; // Assume html if not specified, */* is considered specified
        $format             = $request->getFormat($accept[0]);
        $potential_response = null;
        if (Event::handle('ControllerResponseInFormat', [
            'route'         => $route,
            'accept_header' => $accept,
            'vars'          => $this->vars,
            'response'      => &$potential_response,
        ]) !== Event::stop) {
            if ($redirect !== false) {
                $event->setResponse(new RedirectResponse($redirect));
            } elseif ($format === 'json') {
                $event->setResponse(new JsonResponse($response));
            } elseif (!\is_null($template)) {
                $event->setResponse($this->render($template, $this->vars, new Response(status: $status ?? Response::HTTP_OK)));
            } else {
                throw new ClientException(_m('Unsupported format: {format}', ['format' => $format]), 406); // 406 Not Acceptable
            }
        } else {
            if (\is_null($potential_response)) {
                throw new BugFoundException("ControllerResponseInFormat for route '{$route}' returned Event::stop but didn't provide a response");
            }
            $event->setResponse($potential_response); // @phpstan-ignore-line
        }

        // Set some inoffensive headers to every controller
        $policy  = $extra_headers['Content-Security-Policy'] ?? "default-src 'self' 'unsafe-inline'; frame-ancestors 'self'; form-action 'self'; style-src 'self' 'unsafe-inline'; img-src * blob: data:;";
        $headers = $event->getResponse()->headers;
        $headers->add($extra_headers);
        foreach ([
            'permissions-policy'        => 'interest-cohort=()',
            'strict-transport-security' => 'max-age=15768000; preload;',
            'vary'                      => 'Accept-Encoding,Cookie',
            'x-frame-options'           => 'SAMEORIGIN',
            'x-xss-protection'          => '1; mode=block',
            'Content-Security-Policy'   => $policy,
            'X-Content-Security-Policy' => $policy,
            'X-WebKit-CSP'              => $policy,
        ] as $name => $value) {
            if (!$headers->has($name)) { // The controller knows better
                $headers->set($name, $value);
            }
        }

        Event::handle('CleanupModule');

        return $event;
    }

    /**
     * Symfony event when the controller throws an exception
     *
     * @codeCoverageIgnore
     */
    public function onKernelException(ExceptionEvent $event): ExceptionEvent
    {
        $except = $event->getThrowable();
        do {
            if ($except instanceof RedirectException) {
                if (($redir = $except->redirect_response) !== null) {
                    $event->setResponse($redir);
                } else {
                    $event->setResponse(new RedirectResponse($event->getRequest()->getPathInfo()));
                }
            }
        } while (($except = $except->getPrevious()) !== null);

        if (!$event->hasResponse() && $_ENV['APP_ENV'] !== 'dev') {
            $this->setErrorResponse($event);
        }

        Event::handle('CleanupModule');

        return $event;
    }

    /**
     * Render an error page (or JSON document) with the proper status code
     *
     * @codeCoverageIgnore
     */
    private function setErrorResponse(ExceptionEvent $event): void
    {
        $except  = $event->getThrowable();
        $headers = [];
        $message = null;
        if ($except instanceof HttpExceptionInterface) {
            $status  = $except->getStatusCode();
            $headers = $except->getHeaders();
        } elseif ($except instanceof NotFoundException) {
            $status = 404;
        } elseif ($except instanceof NotImplementedException) {
            $status  = 501;
            $message = _m('This feature is not available yet.');
        } elseif ($except instanceof ClientException) {
            $status  = $except->getCode() >= 400 && $except->getCode() < 500 ? $except->getCode() : 400;
            $message = $except->getMessage();
        } else {
            $status = 500; // Never disclose details
        }

        if ($status >= 500 && $status !== 501) {
            Log::critical('Uncaught exception: ' . $except->getMessage(), ['exception' => $except]);
        }

        $vars   = ['status_code' => $status, 'status_text' => Response::$statusTexts[$status] ?? 'Error', 'message' => $message];
        try {
            if (!\is_null($actor = Common::actor())) {
                $vars['current_actor'] = $actor;
            }
        } catch (Throwable) {
            // Not crucial
        }
        $accept = $event->getRequest()->getAcceptableContentTypes()[0] ?? 'text/html';
        if (str_contains($accept, 'json')) {
            $response = new JsonResponse(['error' => $message ?: $vars['status_text']]);
        } else {
            try {
                try {
                    $response = $this->render('error.html.twig', $vars);
                } catch (Throwable) { // Panels use the route as context, and it may be what's wrong
                    $event->getRequest()->attributes->set('_route', 'error');
                    $response = $this->render('error.html.twig', $vars);
                }
            } catch (Throwable $e) {
                Log::error("Can't render the error page: " . $e->getMessage(), ['exception' => $e]);
                $response = new Response("{$status} {$vars['status_text']}", headers: ['content-type' => 'text/plain']);
            }
        }
        $response->setStatusCode($status);
        $response->headers->add($headers);
        $response->headers->set('x-frame-options', 'SAMEORIGIN');
        $event->allowCustomResponseCode();
        $event->setResponse($response);
    }

    /**
     * @codeCoverageIgnore
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onKernelController',
            KernelEvents::EXCEPTION  => 'onKernelException',
            KernelEvents::VIEW       => 'onKernelView',
        ];
    }

    /**
     * Get and convert GET parameters. Can be called with `int`, `bool`, `string`, etc
     *
     * @throws Exception
     * @throws Throwable
     * @throws ValidatorException
     *
     * @return null|array|bool|int|string the value or null if no parameter exists
     */
    public function __call(string $method, array $args): array|bool|int|string|null
    {
        switch ($method) {
            case 'int':
            case 'bool':
            case 'string':
                if ($this->request->query->has($args[0])) {
                    return match ($method) {
                        'int'    => $this->request->query->getInt($args[0]),
                        'bool'   => $this->request->query->getBoolean($args[0]),
                        'string' => $this->request->query->get($args[0]),
                        default  => throw new BugFoundException('Inconsistent switch/match spotted'), // @phpstan-ignore-line
                    };
                }

                if (\array_key_exists(1, $args) && ($args[1] instanceof Throwable)) {
                    throw $args[1];
                }

                return null;
            case 'params':
                return $this->request->query->all();
            default:
                // @codeCoverageIgnoreStart
                Log::critical($m = "Method '{$method}' on class App\\Core\\Controller not found (__call)");
                throw new RuntimeException($m);
                // @codeCoverageIgnoreEnd
        }
    }
}
