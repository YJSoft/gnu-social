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
 * Change the settings of the site
 *
 * @package  GNUsocial
 * @category Controller
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace App\Controller;

use App\Core\Controller;
use App\Core\Event;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Util\Common;
use App\Util\Exception\RedirectException;
use App\Util\Form\SiteSettings;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener;

class AdminPanel extends Controller
{
    public function __construct(
        RequestStack $request_stack,
        #[Autowire(service: 'cache.messenger.restart_workers_signal')]
        private CacheItemPoolInterface $restart_signal,
    ) {
        parent::__construct($request_stack);
    }

    /**
     * Handler for the site admin panel section. Allows the
     * administrator to change various configuration options
     */
    public function site(Request $request): array
    {
        $this->denyAccessUnlessGranted('ROLE_OPERATOR');

        $categories = [];
        $open       = $this->string('open');
        foreach (SiteSettings::categories() as $id => $category) {
            $details_id = "settings-{$id}-details";
            $form       = self::categoryForm($id, $category['fields']);
            $form->handleRequest($request);
            if ($form->isSubmitted()) {
                $open = $details_id;
                if ($id === 'access' && $form->get('password-min_length')->getData() > $form->get('password-max_length')->getData()) {
                    $form->get('password-max_length')->addError(new FormError(_m('It can\'t be shorter than the shortest one')));
                }
                if ($form->isValid()) {
                    $this->save($category['fields'], $form);
                    $this->addFlash('site_settings', _m('Settings saved'));
                    throw new RedirectException('panel', ['open' => $details_id, '_fragment' => $details_id]);
                }
            }
            $categories[$details_id] = ['title' => $category['title'], 'desc' => $category['desc'], 'form' => $form->createView()];
        }

        $links = [];
        Event::handle('PopulateAdminLinks', [&$links]);

        return [
            '_template'          => 'config/admin.html.twig',
            'links'              => $links,
            'categories'         => $categories,
            'open_details_query' => $open,
        ];
    }

    /**
     * @param array<string, array> $fields see SiteSettings::categories
     */
    private static function categoryForm(string $id, array $fields): FormInterface
    {
        $definition = [];
        foreach ($fields as $key => [$type, $options, $transformer]) {
            $value = Common::config(...explode(':', $key));
            if (!\is_null($transformer)) {
                $options['transformer'] = $transformer;
            }
            $definition[] = [self::fieldName($key), $type, ['data' => $value, ...$options]];
        }
        return Form::create([...$definition, ["save_site_{$id}", SubmitType::class, ['label' => _m('Save')]]]);
    }

    private static function fieldName(string $key): string
    {
        return str_replace(':', '-', $key);
    }

    /**
     * Store the settings that were changed
     *
     * @param array<string, array> $fields
     */
    private function save(array $fields, FormInterface $form): void
    {
        $changes = [];
        foreach ($fields as $key => [, , $transformer]) {
            [$section, $setting] = explode(':', $key);
            $old                 = Common::config($section, $setting);
            $new                 = $form->get(self::fieldName($key))->getData() ?? false; // No limit
            // What's shown may be rounded, so don't replace it if it looks the same
            $shown = fn (mixed $value) => \is_null($transformer) ? $value : $transformer->transform($value);
            if ($shown($old) !== $shown($new)) {
                $changes[$section][$setting] = $new;
            }
        }
        if ($changes !== []) {
            Common::setConfigs($changes);
            // The queue workers loaded the previous settings, so ask them to start again
            $item = $this->restart_signal->getItem(StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY);
            $this->restart_signal->save($item->set(microtime(true)));
        }
    }
}
