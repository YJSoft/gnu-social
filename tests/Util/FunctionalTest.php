<?php

declare(strict_types = 1);

namespace App\Tests\Util;

use App\Util\Functional;
use App\Util\GNUsocialTestCase;

class FunctionalTest extends GNUsocialTestCase
{
    public function testCartesianProduct()
    {
        static::assertSame([], Functional::cartesianProduct([]));
        static::assertSame(['a', 'b'], Functional::cartesianProduct([['a', 'b']]));
        static::assertSame(['a1', 'a2', 'b1', 'b2'], Functional::cartesianProduct([['a', 'b'], ['1', '2']]));
        static::assertSame(['a-1-x', 'a-1_x', 'a_1-x', 'a_1_x'], Functional::cartesianProduct([['a'], ['1'], ['x']], separator: ['-', '_']));
        static::assertSame([], Functional::cartesianProduct([['a'], []]));
    }
}
