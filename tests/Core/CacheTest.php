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

namespace App\Test\Core;

use App\Core\Cache;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

\define('REDIS_DSN', $_SERVER['REDIS_DSN'] ?? 'redis://redis');

class CacheTest extends GNUsocialTestCase
{
    private static array $original_state;

    private static function staticProperties(): array
    {
        return [[Common::class, 'config'], [Common::class, 'defaults'], [Cache::class, 'pools'], [Cache::class, 'redis']];
    }

    /**
     * We replace the global configuration and cache, so put them back for the other tests
     */
    public static function setUpBeforeClass(): void
    {
        self::$original_state = array_map(fn ($p) => (new ReflectionClass($p[0]))->getStaticPropertyValue($p[1]), self::staticProperties());
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::staticProperties() as $i => [$class, $property]) {
            (new ReflectionClass($class))->setStaticPropertyValue($property, self::$original_state[$i]);
        }
        parent::tearDownAfterClass();
    }

    // Needs to return something to conform to the interface
    public function notCalled(mixed $i): array
    {
        static::fail('This should not be called');
    }

    private function doTest(array $adapters, $result_pool, $throws = null, $recompute = \INF)
    {
        static::bootKernel();

        // Setup Common::config to have the values in $conf
        $conf = ['cache' => ['adapters' => $adapters, 'early_recompute' => $recompute]];
        $cb   = $this->createMock(ContainerBagInterface::class);
        static::assertInstanceOf(ContainerBagInterface::class, $cb);
        $cb->method('get')
            ->willReturnMap([['gnusocial', $conf], ['gnusocial_defaults', $conf]]);
        Common::setupConfig($cb);

        if ($throws != null) {
            $this->expectException($throws);
        }

        Cache::setupCache();

        $reflector = new ReflectionClass('App\Core\Cache');
        $pools     = $reflector->getStaticPropertyValue('pools');
        foreach ($result_pool as $name => $type) {
            static::assertInstanceOf($type, $pools[$name]);
        }
    }

    public function testConfigurationParsingSingle()
    {
        self::doTest(['default' => REDIS_DSN], ['default' => \Symfony\Component\Cache\Adapter\RedisAdapter::class]);
    }

    public function testConfigurationParsingCluster1()
    {
        self::doTest(['default' => REDIS_DSN . ';redis://redis'], ['default' => \Symfony\Component\Cache\Adapter\RedisAdapter::class], \App\Util\Exception\ConfigurationException::class);
    }

    // /**
    // * This requires extra server configuration, but the code was tested
    // * manually and works, so it'll be excluded from automatic tests, for now, at least
    // */
    // public function testConfigurationParsingCluster2()
    // {
    //     self::doTest(['default' => REDIS_DSN . ':6379;redis://redis:6379'], ['default' => \Symfony\Component\Cache\Adapter\RedisAdapter::class]);
    // }

    public function testConfigurationParsingFallBack()
    {
        self::doTest(['default' => REDIS_DSN . ',filesystem'], ['default' => \Symfony\Component\Cache\Adapter\ChainAdapter::class]);
    }

    public function testConfigurationParsingMultiple()
    {
        self::doTest(['default' => REDIS_DSN, 'file' => 'filesystem://test'], ['default' => \Symfony\Component\Cache\Adapter\RedisAdapter::class, 'file' => \Symfony\Component\Cache\Adapter\FilesystemAdapter::class]);
    }

    public function testGeneralImplementation()
    {
        // Need a connection to run the tests
        self::doTest(['default' => REDIS_DSN], ['default' => \Symfony\Component\Cache\Adapter\RedisAdapter::class]);

        static::assertSame('value', Cache::get('test', fn ($i) => 'value'));
        Cache::set('test', 'other_value');
        static::assertSame('other_value', Cache::get('test', fn ($i) => 'value'));
        static::assertTrue(Cache::delete('test'));
    }

    private function _testRedis($recompute = \INF)
    {
        self::doTest(['default' => REDIS_DSN], ['default' => \Symfony\Component\Cache\Adapter\RedisAdapter::class], throws: null, recompute: $recompute);

        // Redis supports lists directly, uses different implementation
        $key = 'test' . time();
        static::assertSame([], Cache::getList($key . '0', fn ($i) => []));
        static::assertSame(['foo'], Cache::getList($key . '1', fn ($i) => ['foo']));
        static::assertSame(['foo', 'bar'], Cache::getList($key, fn ($i) => ['foo', 'bar']));
        static::assertSame(['foo', 'bar'], Cache::getList($key, [$this, 'notCalled'])); // Repeat to test no recompute lrange
        Cache::listPushLeft($key, 'quux');
        static::assertSame(['quux', 'foo', 'bar'], Cache::getList($key, [$this, 'notCalled']));
        Cache::listPushLeft($key, 'foobar', max_count: 2);
        static::assertSame(['foobar', 'quux'], Cache::getList($key, [$this, 'notCalled']));
        Cache::listPushRight($key, 'foo');
        static::assertSame(['foobar', 'quux', 'foo'], Cache::getList($key, [$this, 'notCalled']));
        Cache::listPushRight($key, 'bar', max_count: 2);
        static::assertSame(['foo', 'bar'], Cache::getList($key, [$this, 'notCalled']));
        static::assertTrue(Cache::deleteList($key));
    }

    public function testRedisImplementation()
    {
        $this->_testRedis();
    }

    public function testRedisImplementationNoEarlyRecompute()
    {
        $this->_testRedis(null);
    }

    public function testNonRedisImplementation()
    {
        self::doTest(['file' => 'filesystem://test'], ['file' => \Symfony\Component\Cache\Adapter\FilesystemAdapter::class]);

        $key = 'test' . time();
        static::assertSame([], Cache::getList($key . '0', fn ($i) => [], pool: 'file'));
        static::assertSame(['foo'], Cache::getList($key . '1', fn ($i) => ['foo'], pool: 'file'));
        static::assertSame(['foo', 'bar'], Cache::getList($key, fn ($i) => ['foo', 'bar'], pool: 'file'));
        static::assertSame(['foo', 'bar'], Cache::getList($key, [$this, 'notCalled'], pool: 'file')); // Repeat to test no recompute lrange
        Cache::listPushLeft($key, 'quux', pool: 'file');
        static::assertSame(['quux', 'foo', 'bar'], Cache::getList($key, [$this, 'notCalled'], pool: 'file'));
        Cache::listPushLeft($key, 'foobar', max_count: 2, pool: 'file');
        static::assertSame(['foobar', 'quux'], Cache::getList($key, [$this, 'notCalled'], pool: 'file'));
        Cache::listPushRight($key, 'foo', pool: 'file');
        static::assertSame(['foobar', 'quux', 'foo'], Cache::getList($key, [$this, 'notCalled'], pool: 'file'));
        Cache::listPushRight($key, 'bar', max_count: 2, pool: 'file');
        static::assertSame(['foo', 'bar'], Cache::getList($key, [$this, 'notCalled'], pool: 'file'));
        static::assertTrue(Cache::deleteList($key, pool: 'file'));
    }

    public static function adapters(): array
    {
        // The second one is another database in the same server
        return [[REDIS_DSN], [REDIS_DSN . '/1'], ['filesystem']];
    }

    #[DataProvider('adapters')]
    public function testEveryAdapter(string $adapter)
    {
        self::doTest(['default' => $adapter], []);
        $key = 'test:{key}/@' . $adapter; // With the characters that Symfony reserves
        static::assertFalse(Cache::exists($key));
        static::assertSame(1, Cache::incr($key));
        static::assertSame(2, Cache::incr($key));
        static::assertTrue(Cache::exists($key));

        $calculate = fn () => ['a' => '1', 'b' => '2'];
        static::assertSame($calculate(), Cache::getHashMap("{$key}-map", $calculate));
        static::assertSame($calculate(), Cache::getHashMap("{$key}-map", fn () => static::fail('It is cached')));
        static::assertSame('2', Cache::getHashMapKey("{$key}-map", 'b', $calculate));

        $range = fn (int $left, ?int $right) => Cache::getList("{$key}-list", fn () => range(1, 10), max_count: 5, left: $left, right: $right);
        static::assertSame([2, 3], $range(1, 3));
        static::assertSame([1, 2], $range(0, 2)); // Already cached
        static::assertSame([4, 5], $range(3, 5));

        Cache::clear();
        static::assertFalse(Cache::exists("{$key}-list"));
        static::assertFalse(Cache::exists("{$key}-map"));
    }

    public function testRedisDatabases()
    {
        self::doTest(['default' => REDIS_DSN, 'other' => REDIS_DSN . '/1'], []);
        Cache::set('test-database', 'a');
        static::assertFalse(Cache::exists('test-database', pool: 'other'));
        Cache::clear();
    }
}
