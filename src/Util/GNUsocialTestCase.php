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

use App\Core\GNUsocial;
use Functional as F;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

class GNUsocialTestCase extends WebTestCase
{
    public static GNUsocial $social;
    protected static TestContainer|null $container = null;
    private static bool $initialized               = false;

    /**
     * Provide our own initialization for testing
     */
    public static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        $client = parent::createClient($options, $server);
        self::do_setup();
        return $client;
    }

    public static function bootKernel(array $options = []): KernelInterface
    {
        $kernel = parent::bootKernel();
        self::do_setup();
        return $kernel;
    }

    private static function do_setup()
    {
        if (!self::$initialized) {
            // We utilize the filesystem as shared mutable state to coordinate between processes
            touch('/tmp/test-initialization-lock-file');
            $lockFile = fopen('/tmp/test-initialization-lock-file', 'r');

            // Attempt to get an exclusive lock - first process wins
            if (flock($lockFile, \LOCK_EX | \LOCK_NB)) {
                // Since we are the single process that has an exclusive lock, we run the initialization
                self::initialize();
            } else {
                // If no exclusive lock is available, block until the first process is done with initialization
                flock($lockFile, \LOCK_SH);
            }
            self::$initialized = true;
        }
    }

    private static function initialize()
    {
        static::$container = self::$kernel->getContainer()->get('test.service_container');
        $services          = F\map(
            (new ReflectionClass(GNUsocial::class))->getMethod('__construct')->getParameters(),
            fn ($p) => static::$container->get((string) $p->getType()),
        );
        self::$social = new GNUsocial(...$services);
    }

    protected function getGNUsocial(): GNUsocial
    {
        return self::$social;
    }
}
