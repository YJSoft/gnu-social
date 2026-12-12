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
 * Handle network public feed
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
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\InvalidFormException;
use App\Util\Formatting;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;

class AdminPanel extends Controller
{
    /**
     * Handler for the site admin panel section. Allows the
     * administrator to change various configuration options
     */
    public function site(Request $request)
    {
        $this->denyAccessUnlessGranted('ROLE_OPERATOR');
        $defaults = Common::getConfigDefaults();
        $options  = [];
        foreach ($defaults as $key => $inner) {
            $options[$key] = [];
            foreach (array_keys($inner) as $inner_key) {
                $options[_m($key)][_m($inner_key)] = "{$key}:{$inner_key}";
            }
        }

        $form = Form::create([
            ['setting', ChoiceType::class, ['label' => _m('Setting'), 'choices' => $options]],
            ['value',   TextType::class,   ['label' => _m('Value')]],
            ['save_admin',    SubmitType::class, ['label' => _m('Set site setting')]],
        ]);

        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            $data = $form->getData();
            if ($form->isValid() && \array_key_exists('setting', $data)) {
                [$section, $setting] = explode(':', $data['setting']);
                if (!\array_key_exists($section, $defaults) || !\array_key_exists($setting, $defaults[$section])) {
                    // @codeCoverageIgnoreStart
                    throw new ClientException(_m('The supplied field doesn\'t exist'));
                    // @codeCoverageIgnoreEnd
                }

                $default   = $defaults[$section][$setting];
                $value     = self::parseValue($data['value'] ?? '', $default);
                $old_value = Common::config($section, $setting);
                Common::setConfig($section, $setting, $value);
                return [
                    '_template' => 'config/admin.html.twig',
                    'form'      => $form->createView(),
                    'old_value' => self::showValue($old_value),
                    'default'   => self::showValue($default),
                ];
            } else {
                // @codeCoverageIgnoreStart
                throw new InvalidFormException();
                // @codeCoverageIgnoreEnd
            }
        }

        return [
            '_template' => 'config/admin.html.twig',
            'form'      => $form->createView(),
        ];
    }

    /**
     * Convert the user input to the type of the setting, which is the one of its default value
     *
     * @throws ClientException if it isn't valid
     */
    private static function parseValue(string $input, mixed $default): mixed
    {
        $value = match (get_debug_type($default)) {
            'bool'  => filter_var($input, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE),
            'int'   => filter_var($input, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE),
            'float' => filter_var($input, \FILTER_VALIDATE_FLOAT, \FILTER_NULL_ON_FAILURE),
            'array' => Formatting::toArray($input, $list) ? $list : null,
            // Without a default there's no type to go by
            'null'  => filter_var($input, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? (\in_array($input, ['true', 'false']) ? $input === 'true' : $input),
            default => $input,
        };
        if (\is_null($value)) {
            throw new ClientException(_m('The given value isn\'t valid, this setting is of type {type}', ['{type}' => get_debug_type($default)]));
        }
        return $value;
    }

    private static function showValue(mixed $value): string
    {
        return match (true) {
            \is_bool($value)  => $value ? 'true' : 'false',
            \is_array($value) => implode(', ', array_map(fn ($v) => \is_scalar($v) ? (string) $v : json_encode($v), $value)),
            default           => (string) $value,
        };
    }
}
