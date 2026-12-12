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

namespace App\Test;

use PHPUnit\Framework\ExpectationFailedException;
use Throwable;

/**
 * Like PHPUnit's `expectException`, but can be used more than once in each test
 */
trait AssertThrows
{
    /**
     * @param class-string<Throwable> $class
     */
    public static function assertThrows(string $class, callable $execute, ?callable $inspect = null): void
    {
        try {
            $execute();
        } catch (ExpectationFailedException $e) {
            throw $e;
        } catch (Throwable $e) {
            static::assertInstanceOf($class, $e, $e->getMessage());
            if (!\is_null($inspect)) {
                $inspect($e);
            }
            return;
        }
        static::fail("Failed asserting that exception of type \"{$class}\" is thrown.");
    }
}
