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
 * Main GNU social entry point
 *
 * @package   GNUsocial
 * @category  Framework
 *
 * StatusNet and GNU social 1
 *
 * @author    Refer to CREDITS.md
 * @copyright 2010 Free Software Foundation, Inc http://www.fsf.org
 *
 * GNU social 2
 * @author    Bruno Casteleiro <brunoccast@fc.up.pt>
 * @author    Diogo Cordeiro <diogo@fc.up.pt>
 *
 * GNU social 3
 * @author    Diogo Cordeiro <mail@diogo.site>
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2018-2022 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace App\Core;

use function App\Core\I18n\_m;
use App\Core\I18n\I18n;
use App\Kernel;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\ConfigurationException;
use App\Util\Exception\NotFoundException;
use App\Util\Formatting;
use App\Util\HTML;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security as SSecurity;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Component\Yaml;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;
use Throwable;
use Twig\Environment;

/**
 * @codeCoverageIgnore
 */
class GNUsocial implements EventSubscriberInterface
{
    use TargetPathTrait;

    protected bool $initialized = false;
    protected LoggerInterface $logger;
    protected TranslatorInterface $translator;
    protected EntityManagerInterface $entity_manager;
    protected RouterInterface $router;
    protected FormFactoryInterface $form_factory;
    protected MessageBusInterface $message_bus;
    protected EventDispatcherInterface $event_dispatcher;
    protected SSecurity $security;
    protected ModuleManager $module_manager;
    protected HttpClientInterface $client;
    protected HtmlSanitizerInterface $sanitizer;
    protected ContainerBagInterface $config;
    protected Environment $twig;
    protected ?Request $request;
    protected MailerInterface $mailer_helper;
    protected VerifyEmailHelperInterface $email_verify_helper;
    protected ResetPasswordHelperInterface $reset_password_helper;

    /**
     * Symfony dependency injection gives us access to these services
     */
    public function __construct(
        LoggerInterface $logger,
        TranslatorInterface $trans,
        EntityManagerInterface $em,
        RouterInterface $router,
        FormFactoryInterface $ff,
        MessageBusInterface $mb,
        EventDispatcherInterface $ed,
        SSecurity $sec,
        ModuleManager $mm,
        HttpClientInterface $cl,
        HtmlSanitizerInterface $san,
        ContainerBagInterface $conf,
        Environment $twig,
        RequestStack $request_stack,
        MailerInterface $mailer,
        VerifyEmailHelperInterface $email_verify_helper,
        ResetPasswordHelperInterface $reset_helper,
    ) {
        $this->logger                = $logger;
        $this->translator            = $trans;
        $this->entity_manager        = $em;
        $this->router                = $router;
        $this->form_factory          = $ff;
        $this->message_bus           = $mb;
        $this->event_dispatcher      = $ed;
        $this->security              = $sec;
        $this->module_manager        = $mm;
        $this->client                = $cl;
        $this->sanitizer             = $san;
        $this->config                = $conf;
        $this->twig                  = $twig;
        $this->request               = $request_stack->getCurrentRequest();
        $this->mailer_helper         = $mailer;
        $this->email_verify_helper   = $email_verify_helper;
        $this->reset_password_helper = $reset_helper;

        $this->initialize();
    }

    /**
     * Store these services to be accessed statically and load modules
     *
     * @throws ConfigurationException
     */
    public function initialize(): void
    {
        if (!\is_null($this->request)) {
            Common::setRequest($this->request); // There can be more than one, in the same process
        }
        if (!$this->initialized) {
            Common::setupConfig($this->config);
            Log::setLogger($this->logger);
            Event::setDispatcher($this->event_dispatcher);
            I18n::setTranslator($this->translator);
            DB::setManager($this->entity_manager);
            Form::setFactory($this->form_factory);
            Queue::setMessageBus($this->message_bus);
            Security::setHelper($this->security);
            HTML::setSanitizer($this->sanitizer);
            Router::setRouter($this->router);
            HTTPClient::setClient($this->client);
            Mailer::setHelpers($this->mailer_helper, $this->email_verify_helper, $this->reset_password_helper);
            Formatting::setTwig($this->twig);
            Cache::setupCache();

            DB::initTableMap();

            // Events are preloaded on compilation, but set at runtime, along with configuration
            $this->module_manager->loadModules();

            $this->initialized = true;
        }
    }

    /**
     * Before the router, as when it isn't cached it asks the modules for their routes
     */
    public function onKernelRequestFirst(RequestEvent $event): void
    {
        $this->request = $event->getRequest();
        $this->initialize();
    }

    /**
     * Event very early on in the Symfony HTTP lifecycle, but after everything is registered
     * where we get access to the event dispatcher
     */
    public function onKernelRequest(RequestEvent $event): RequestEvent
    {
        $this->request = $event->getRequest();

        // Save the target path, so we can redirect back after logging in. Applications don't, and have no use for a session
        if (!(!$event->isMainRequest() || $this->request->isXmlHttpRequest() || Common::isRoute(['login', 'register', 'logout']) || str_starts_with($this->request->getPathInfo(), '/api/'))) {
            $this->saveTargetPath($this->request->getSession(), 'main', $this->request->getBaseUrl());
        }

        $this->initialize();
        $this->setLocale();
        Event::handle('InitializeModule');
        return $event;
    }

    public function onKernelRequestEarly(RequestEvent $event): void
    {
        $this->request = $event->getRequest();
        $this->initialize();
        // The opposite of what Router::url does
        foreach (Router::UUID_ARGS as $arg => [$entity, $message]) {
            if (!\is_null($public_id = $this->request->attributes->get($arg))) {
                try {
                    $this->request->attributes->set($arg, $entity::idFromPublic((string) $public_id));
                } catch (NotFoundException $e) {
                    throw new ClientException(_m($message), 404, $e);
                }
            }
        }
    }

    /**
     * If the request failed early (e.g. no route matches), we weren't initialized yet, but error pages need us to be
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->getRequest()->attributes->has('_route')) {
            $event->getRequest()->attributes->set('_route', 'error');
        }
        if (!$this->initialized) {
            $this->request = $event->getRequest();
            $this->initialize();
            Event::handle('InitializeModule');
        }
        try {
            $this->setLocale();
        } catch (Throwable $e) {
            // Whatever failed may be what we need to find out the language, so show the error in the default one
            Log::warning('Could not set the language of the error page: ' . $e->getMessage());
        }
    }

    /**
     * Use the language of the current user, or the one their browser asks for, in everything that's translated by Symfony,
     * such as templates, dates and validation messages. Needs the user to have been loaded
     */
    private function setLocale(): void
    {
        $locale = Common::currentLanguage()->getLocale();
        $this->request->setLocale($locale);
        if ($this->translator instanceof LocaleAwareInterface) {
            $this->translator->setLocale($locale);
        }
    }

    /**
     * Event after everything is initialized when using the `bin/console` command
     *
     * @throws ConfigurationException
     */
    public function onCommand(ConsoleCommandEvent $event): ConsoleCommandEvent
    {
        $this->initialize();
        $this->useSiteUrl();
        // Otherwise the queue worker wouldn't know, for instance, of any protocol to federate notes with
        Event::handle('InitializeModule');
        return $event;
    }

    /**
     * Without a request there's nowhere to take the host from, and what the queue worker sends to other servers
     * includes URLs. Has to be done for each message, since Symfony resets this after handling each of them
     */
    public function useSiteUrl(): void
    {
        if (!empty($server = Common::config('site', 'server'))) {
            $this->router->getContext()->setHost($server)->setScheme(Common::config('site', 'ssl') === 'never' ? 'http' : 'https');
        }
    }

    /**
     * Load configuration files
     *
     * Happens at "compile time"
     *
     * @codeCoverageIgnore
     */
    public static function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        // Overriding doesn't work as we want, overrides the top-most key, do it manually
        $local_file = INSTALLDIR . '/social.local.yaml';
        if (!file_exists($local_file) && !empty($domain = $_ENV['CONFIG_DOMAIN'] ?? null)) {
            $node_name = $_ENV['CONFIG_NODE_NAME'] ?? $domain;
            $yaml      = (new Yaml\Dumper(indentation: 2))->dump(['parameters' => ['locals' => ['gnusocial' => ['site' => ['server' => $domain, 'name' => $node_name]]]]], Yaml\Yaml::DUMP_OBJECT_AS_MAP);
            file_put_contents($local_file, $yaml);
        }

        // Load .local
        $locals = [];
        if (file_exists($local_file)) { // Otherwise, such as while installing the dependencies, it isn't configured yet
            $loader->load($local_file);
            $locals = $container->getParameter('locals') ?? [];
            $container->getParameterBag()->remove('locals');
        }

        // Load normal config
        $loader->load(INSTALLDIR . '/social' . Kernel::CONFIG_EXTS, 'glob');
        $defaults = $container->getParameter('gnusocial');
        $config   = self::mergeConfig($defaults, $locals['gnusocial'] ?? []);

        // Load module config. It's available both as `Common::config($module, ...)` and as properties of the
        // module (see Module::loadConfig) and may be overridden as either `locals.gnusocial.$module` or `locals.$module`
        $by_type = ['components' => [], 'plugins' => []];
        foreach (ModuleManager::configureContainer($container, $loader) as $mod => $type) {
            $module_defaults = $container->getParameter($mod);
            $container->getParameterBag()->remove($mod);
            $defaults[$mod]       = self::mergeConfig($module_defaults, $defaults[$mod] ?? []);
            $config[$mod]         = self::mergeConfig($defaults[$mod], $locals['gnusocial'][$mod] ?? [], $locals[$mod] ?? []);
            $by_type[$type][$mod] = array_intersect_key($config[$mod], $module_defaults);
        }
        foreach ($by_type as $type => $modules) {
            $container->setParameter($type, $modules);
        }
        $container->setParameter('gnusocial', $config);
        $container->setParameter('gnusocial_defaults', $defaults);
    }

    /**
     * Same as `array_replace_recursive`, except that lists are replaced as a whole, since otherwise it wouldn't be
     * possible to remove elements from them
     */
    public static function mergeConfig(array $config, array ...$overrides): array
    {
        foreach ($overrides as $override) {
            foreach ($override as $key => $value) {
                $old          = $config[$key] ?? null;
                $config[$key] = \is_array($value) && \is_array($old) && !array_is_list($old) ? self::mergeConfig($old, $value) : $value;
            }
        }
        return $config;
    }

    /**
     * Tell Symfony which events we want to listen to, which Symfony detects and auto-wires
     * due to this implementing the `EventSubscriberInterface`
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // After routing (32), but before the security firewall (8), which loads our users; modules only after that
            KernelEvents::REQUEST => [['onKernelRequestFirst', 33], ['onKernelRequestEarly', 9], ['onKernelRequest', 0]],
            // Before any other, as these need us initialized
            KernelEvents::EXCEPTION           => ['onKernelException', 255],
            'console.command'                 => 'onCommand',
            WorkerMessageReceivedEvent::class => 'useSiteUrl',
        ];
    }
}
