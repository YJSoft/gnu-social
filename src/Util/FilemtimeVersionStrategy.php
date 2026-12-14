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

namespace App\Util;

use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Gives each asset its last modification time as version, so browsers get it again as soon as it changes,
 * rather than keeping what they had for as long as they guess it hasn't
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class FilemtimeVersionStrategy implements VersionStrategyInterface
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/public')]
        private readonly string $public_dir,
    ) {
    }

    public function getVersion(string $path): string
    {
        $file = $this->public_dir . '/' . ltrim(parse_url($path, \PHP_URL_PATH) ?? '', '/');
        // Not one of ours, such as what's from another server or generated
        if (str_contains($file, '..') || !is_file($file)) {
            return '';
        }
        return (string) filemtime($file);
    }

    public function applyVersion(string $path): string
    {
        $version = $this->getVersion($path);
        if ($version === '') {
            return $path;
        }
        return $path . (str_contains($path, '?') ? '&' : '?') . 'v=' . $version;
    }
}
