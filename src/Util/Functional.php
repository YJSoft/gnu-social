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
 * String formatting utilities
 *
 * @package   GNUsocial
 * @category  Util
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace App\Util;

use Stringable;

abstract class Functional
{
    /**
     * Every combination of one element of each collection, joined by $separator. If
     * given multiple separators, the result has the combinations with each of them
     *
     * @param array<array<string|Stringable>> $collections
     * @param string|string[]                 $separator
     *
     * @return string[]
     */
    public static function cartesianProduct(array $collections, string|array $separator = ''): array
    {
        $aggregation = array_map(fn ($element) => (string) $element, array_shift($collections) ?? []);
        foreach ($collections as $collection) {
            $left        = $aggregation;
            $aggregation = [];
            foreach ($left as $l) {
                foreach ($collection as $r) {
                    foreach ((array) $separator as $sep) {
                        $aggregation[] = "{$l}{$sep}{$r}";
                    }
                }
            }
        }

        return $aggregation;
    }
}
