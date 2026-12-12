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

namespace App\Core;

use App\Util\Common;
use App\Util\Exception\ConfigurationException;
use Functional as F;
use Memcached;
use Redis;
use RedisCluster;
use Symfony\Component\Cache\Adapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\CacheItem;

abstract class Cache
{
    protected static array $pools;

    /**
     * @property ?Redis $redis
     */
    protected static mixed $redis;

    /**
     * Configure a cache pool, with adapters taken from `ENV_VAR`.
     * We may want multiple of these in the future, but for now it seems
     * unnecessary
     */
    public static function setupCache()
    {
        self::$pools = [];
        self::$redis = null;

        $adapters = [];
        foreach (Common::config('cache', 'adapters') as $pool => $val) {
            self::$pools[$pool] = [];
            self::$redis[$pool] = [];
            foreach (explode(',', $val) as $dsn) {
                if (str_contains($dsn, '://')) {
                    [$scheme, $rest] = explode('://', $dsn);
                } else {
                    $scheme = $dsn;
                    $rest   = '';
                }
                switch ($scheme) {
                    case 'redis':
                        // Redis can have multiple servers, but we want to take proper advantage of
                        // redis, not just as a key value store, but using it's datastructures
                        $dsns = explode(';', $dsn);
                        if (\count($dsns) === 1) {
                            $class = Redis::class;
                            $r     = new Redis();
                            // redis://host[:port][/database], or redis:///path/to/socket[?database=number]
                            [$address, $query] = [...explode('?', $rest, 2), ''];
                            if (str_starts_with($address, '/')) {
                                parse_str($query, $options);
                                $database = $options['database'] ?? 0;
                                $r->pconnect($address);
                            } else {
                                $url      = parse_url("redis://{$address}");
                                $database = trim($url['path'] ?? '', '/');
                                $r->pconnect($url['host'], $url['port'] ?? 6379);
                            }
                            $r->select((int) $database); // Always, since the connection may have been used before
                        } else {
                            // @codeCoverageIgnoreStart
                            // This requires extra server configuration, but the code was tested
                            // manually and works, so it'll be excluded from automatic tests, for now, at least
                            if (F\Every($dsns, function ($str) {
                                [$scheme, $rest] = explode('://', $str);
                                return str_contains($rest, ':');
                            }) == false) {
                                throw new ConfigurationException('The configuration of a redis cluster requires specifying the ports to use');
                            }
                            $class = RedisCluster::class; // true for persistent connection
                            $seeds = F\Map($dsns, fn ($str) => explode('://', $str)[1]);
                            $r     = new RedisCluster(name: null, seeds: $seeds, timeout: 0.0, read_timeout: 0.0, persistent: true);
                            // Distribute reads randomly
                            $r->setOption($class::OPT_SLAVE_FAILOVER, $class::FAILOVER_DISTRIBUTE);
                            // @codeCoverageIgnoreEnd
                        }
                        // Improved serializer
                        // (not all builds of phpredis include msgpack/igbinary support)
                        $r->setOption($class::OPT_SERIALIZER, match (true) {
                            \defined("{$class}::SERIALIZER_MSGPACK")  => \constant("{$class}::SERIALIZER_MSGPACK"),
                            \defined("{$class}::SERIALIZER_IGBINARY") => \constant("{$class}::SERIALIZER_IGBINARY"),
                            default                                   => $class::SERIALIZER_PHP,
                        });
                        // Persistent connection
                        $r->setOption($class::OPT_TCP_KEEPALIVE, true);
                        // Use LZ4 for the improved decompression speed (while keeping an okay compression ratio)
                        if (\defined("{$class}::COMPRESSION_LZ4")) {
                            $r->setOption($class::OPT_COMPRESSION, \constant("{$class}::COMPRESSION_LZ4"));
                        }
                        self::$redis[$pool] = $r;
                        $adapters[$pool][]  = new Adapter\RedisAdapter($r);
                        break;
                    case 'memcached':
                        // @codeCoverageIgnoreStart
                        // These all are excluded from automatic testing, as they require an unreasonable amount
                        // of configuration in the testing environment. The code is really simple, so it should work
                        // memcached can also have multiple servers
                        // host:port:weight?
                        $dsns      = explode(';', $dsn);
                        $servers   = F\map($dsns, fn ($dsn) => explode(':', $dsn));
                        $memcached = new Memcached();
                        $memcached->addServers($servers);
                        $adapters[$pool][] = new Adapter\MemcachedAdapter($memcached);
                        break;
                    case 'filesystem':
                        // In the directory given, or ours, as the default one is shared with everything in this computer
                        $adapters[$pool][] = new Adapter\FilesystemAdapter(directory: $rest ?: INSTALLDIR . '/var/cache/data-' . $_ENV['APP_ENV']);
                        break;
                    case 'apcu':
                        $adapters[$pool][] = new Adapter\ApcuAdapter();
                        break;
                    case 'opcache':
                        $adapters[$pool][] = new Adapter\PhpArrayAdapter($rest, new Adapter\FilesystemAdapter($rest . '.fallback'));
                        break;
                    case 'doctrine':
                        $adapters[$pool][] = new Adapter\PdoAdapter($dsn);
                        break;
                    default:
                        Log::error("Unknown or discouraged cache scheme '{$scheme}'");
                        return;
                        // @codeCoverageIgnoreEnd
                }
            }

            if (self::$redis[$pool] == null) {
                unset(self::$redis[$pool]);
            }

            if (\count($adapters[$pool]) === 1) {
                self::$pools[$pool] = array_pop($adapters[$pool]);
            } else {
                self::$pools[$pool] = new ChainAdapter($adapters[$pool]);
            }
        }
    }

    /**
     * Worker function for doing redis requests that may need to be recomputed. Given a key, it
     * either uses the configuration value or the object lifetime to statistically determine if a
     * cache entry specified by $key should be recomputed, to avoid cache stampedes (when a lot of keys expire at once)
     */
    private static function redisMaybeRecompute(string $key, callable $recompute, callable $no_recompute, string $pool = 'default', float $beta = 1.0): mixed
    {
        $should_recompute = $beta === \INF || !self::$redis[$pool]->exists($key);
        if (!$should_recompute) {
            $er = Common::config('cache', 'early_recompute');
            if (\is_float($er)) {
                if ($should_recompute = (mt_rand() / mt_getrandmax() > $er)) {
                    Log::info('Item "{key}" elected for early recomputation', ['key' => $key]);
                }
            } elseif ($er === true) {
                if ($should_recompute = ($idletime = self::$redis[$pool]->object('idletime', $key) ?? false) && ($expiry = self::$redis[$pool]->ttl($key) ?? false) && $expiry <= $idletime / 1000 * $beta * log(random_int(1, \PHP_INT_MAX) / \PHP_INT_MAX)) {
                    // @codeCoverageIgnoreStart
                    Log::info('Item "{key}" elected for early recomputation {delta}s before its expiration', [
                        'key'   => $key,
                        'delta' => \sprintf('%.1f', $expiry - microtime(true)),
                    ]);
                    // @codeCoverageIgnoreEnd
                }
            } else {
                $should_recompute = false;
            }
        }
        if ($should_recompute) {
            return $recompute();
        } else {
            return $no_recompute();
        }
    }

    /**
     * Symfony's adapters reserve some characters that redis, and so our keys, can use
     */
    private static function escapeKey(string $key): string
    {
        return rawurlencode($key);
    }

    /**
     * Forget everything
     */
    public static function clear(): void
    {
        foreach (self::$pools as $pool => $adapter) {
            if (isset(self::$redis[$pool])) {
                self::$redis[$pool]->flushDB();
            } else {
                $adapter->clear();
            }
        }
    }

    /**
     * Increment a counter, starting from 0
     *
     * N.B.: Counters aren't serialized, so a given key can only be used either with this or with the other methods
     *
     * @param null|int $ttl seconds until it's reset, counting from the first increment
     */
    public static function incr(string $key, string $pool = 'default', ?int $ttl = null)
    {
        if (isset(self::$redis[$pool])) {
            $value = self::$redis[$pool]->incr($key);
            if ($value === 1 && !\is_null($ttl)) {
                self::$redis[$pool]->expire($key, $ttl);
            }
            return $value;
        } else {
            $value = 1 + self::get($key, fn () => 0, $pool);
            self::set($key, $value, $pool, $ttl);
            return $value;
        }
    }

    /**
     * @param null|int $ttl seconds to keep it for, null for as long as possible
     */
    public static function set(string $key, mixed $value, string $pool = 'default', ?int $ttl = null)
    {
        if (isset(self::$redis[$pool])) {
            return self::$redis[$pool]->set($key, $value, \is_null($ttl) ? null : ['ex' => $ttl]);
        } else {
            // there's no set method, must be done this way
            return self::$pools[$pool]->get(self::escapeKey($key), function ($item) use ($value, $ttl) {
                $item->expiresAfter($ttl);
                return $value;
            }, \INF);
        }
    }

    /**
     * @param callable(mixed, bool &$save): mixed $calculate
     */
    public static function get(string $key, callable $calculate, string $pool = 'default', float $beta = 1.0)
    {
        if (isset(self::$redis[$pool])) {
            return self::redisMaybeRecompute(
                $key,
                recompute: function () use ($key, $calculate, $pool) {
                    $save = true; // Pass by reference
                    $res  = $calculate(null, $save);
                    if ($save) {
                        self::set($key, $res, $pool);
                    }
                    return $res;
                },
                no_recompute: fn () => self::$redis[$pool]->get($key),
                pool: $pool,
                beta: $beta,
            );
        } else {
            return self::$pools[$pool]->get(self::escapeKey($key), $calculate, $beta);
        }
    }

    public static function delete(string $key, string $pool = 'default'): bool
    {
        if (isset(self::$redis[$pool])) {
            return self::$redis[$pool]->del($key) === 1;
        } else {
            return self::$pools[$pool]->delete(self::escapeKey($key));
        }
    }

    public static function exists(string $key, string $pool = 'default'): bool
    {
        if (isset(self::$redis[$pool])) {
            return self::$redis[$pool]->exists($key) === 1;
        } else {
            return self::$pools[$pool]->hasItem(self::escapeKey($key));
        }
    }

    /**
     * Retrieve a list from the cache, with a different implementation
     * for redis and others, trimming to $max_count if given
     *
     * @param string                                                                    $key       Cache key
     * @param callable(?CacheItem $item, bool &$save): (array<int,mixed>|object|string) $calculate
     * @param string                                                                    $pool      Cache pool being used (between different cache managers (of the same or different systems))
     * @param null|int                                                                  $max_count When setting cache, it trims to max count
     * @param null|int                                                                  $left      Offset on Get
     * @param null|int                                                                  $right     Limit on Get
     * @param float                                                                     $beta      Likelihood of recomputing value (1 to infinity)
     */
    public static function getList(string $key, callable $calculate, string $pool = 'default', ?int $max_count = null, ?int $left = null, ?int $right = null, float $beta = 1.0): array
    {
        if (isset(self::$redis[$pool])) {
            return self::redisMaybeRecompute(
                $key,
                recompute: /**
                 * Caculate and trim the list to the correct size
                 */
                function () use ($key, $calculate, $pool, $max_count, $left, $right, $beta) {
                    $save = true; // Pass by reference
                    $res  = $calculate(null, $save);
                    if ($save) {
                        self::setList($key, $res, $pool, $max_count, $beta);
                    }
                    $offset = $left ?? 0;
                    if (\is_null($right) && \is_null($max_count)) {
                        $length = null;
                    } else {
                        $length = ($right ?? $max_count) - $offset;
                    }
                    return \array_slice($res, $offset, $length);
                },
                no_recompute: /**
                 * Fetch (a portion of) the list from the cache
                 */
                function () use ($pool, $key, $left, $right, $max_count) {
                    $res = self::$redis[$pool]->lRange($key, $left ?? 0, ($right ?? $max_count ?? 0) - 1);
                    // Empty lists are not supported by redis, so they're stored as a string
                    return $res ?: [];
                },
                pool: $pool,
                beta: $beta,
            );
        } else {
            $res = self::get(
                $key,
                function (mixed $item, bool &$save) use ($calculate, $max_count) {
                    $res = $calculate($item, $save);
                    // As in redis, -1 is the last element
                    return \is_null($max_count) || $max_count === -1 ? $res : \array_slice($res, 0, $max_count);
                },
                $pool,
                $beta,
            );
            $offset = $left ?? 0;
            return \array_slice($res, $offset, \is_null($right) ? null : $right - $offset);
        }
    }

    /**
     * Set the list
     */
    public static function setList(string $key, array $value, string $pool = 'default', ?int $max_count = null, float $beta = 1.0): void
    {
        if (isset(self::$redis[$pool])) {
            if (empty($value)) {
                self::$redis[$pool]->set($key, []);
            } else {
                self::$redis[$pool] // Ensure atomic
                    ->multi(Redis::MULTI)
                    ->del($key)
                    ->rPush($key, ...$value)
                    // trim to $max_count, unless it's 0
                    ->lTrim($key, 0, $max_count ?? -1)
                    ->exec();
            }
        } else {
            self::set($key, \array_slice($value, 0, $max_count), $pool);
        }
    }

    /**
     * Get a list partially from cache, partially from the DB
     *
     * Uses two fetches in the worst case, but the first is likely cached
     *
     * @param callable(int $limit, int $offset): (array<int,mixed>) $calculate
     */
    public static function getListPartialCache(string $key, callable $calculate, int $max_cache_count, int $left, ?int $right = null, string $pool = 'default', float $beta = 1.0): array
    {
        if ($left < $max_cache_count) {
            $middle         = $max_cache_count;
            $cached_portion = self::getList(
                $key,
                fn () => $calculate(limit: $max_cache_count, offset: 0),
                pool: $pool,
                max_count: $max_cache_count,
                left: $left,
                right: $right,
                beta: $beta,
            );
        } else {
            $middle         = $left;
            $cached_portion = [];
        }

        $right ??= \PHP_INT_MAX;
        $limit = $right - $middle;
        if ($right > $max_cache_count) {
            $non_cached_portion = $calculate(limit: $limit, offset: $middle);
        } else {
            $non_cached_portion = [];
        }

        return [...$cached_portion, ...$non_cached_portion];
    }

    /**
     * Push a value to the list
     */
    public static function listPushLeft(string $key, mixed $value, string $pool = 'default', ?int $max_count = null, float $beta = 1.0): void
    {
        if (isset(self::$redis[$pool])) {
            $res = self::$redis[$pool]
                // doesn't need to be atomic, adding at one end, deleting at the other
                ->multi(Redis::PIPELINE)
                ->lPush($key, $value)
                // trim to $max_count, if given
                ->lTrim($key, 0, ($max_count ?? 0) - 1)
                ->exec();
            // $res has a bool per operation in the pipeline. False means it failed
            if (\in_array(false, $res)) {
                // Empty lists are stored as strings, so you can't push to it. Delete it and then push
                self::$redis[$pool]->multi(Redis::PIPELINE)->del($key)->lPush($key, $value)->exec();
            }
        } else {
            $res = self::get($key, fn () => [], $pool, $beta);
            array_unshift($res, $value);
            if (!\is_null($max_count)) {
                $res = \array_slice($res, 0, $max_count); // Trim away the older values
            }
            self::set($key, $res, $pool);
        }
    }

    /**
     * Push a value to the list
     */
    public static function listPushRight(string $key, mixed $value, string $pool = 'default', ?int $max_count = null, float $beta = 1.0): void
    {
        if (isset(self::$redis[$pool])) {
            $res = self::$redis[$pool]
                // doesn't need to be atomic, adding at one end, deleting at the other
                ->multi(Redis::PIPELINE)
                ->rPush($key, $value)
                // trim to $max_count, if given
                ->lTrim($key, -($max_count ?? 0), -1)
                ->exec();
            // $res has a bool per operation in the pipeline. False means it failed
            if (\in_array(false, $res)) {
                // Empty lists are stored as strings, so you can't push to it. Delete it and then push
                self::$redis[$pool]->multi(Redis::PIPELINE)->del($key)->rPush($key, $value)->exec();
            }
        } else {
            $res   = self::get($key, fn () => [], $pool, $beta);
            $res[] = $value;
            if (!\is_null($max_count)) {
                $res = \array_slice($res, -$max_count, null); // Trim away the older values
            }
            self::set($key, $res, $pool);
        }
    }

    /**
     * Delete a whole list at $key
     */
    public static function deleteList(string $key, string $pool = 'default'): bool
    {
        if (isset(self::$redis[$pool])) {
            return self::$redis[$pool]->del($key) === 1;
        } else {
            return self::delete($key, $pool);
        }
    }

    /**
     * Retrieve a hashmap from the cache, with a different implementation
     * for redis and others. Different from lists, works with string map_keys
     *
     * @param callable(?CacheItem $item, bool &$save): (array<string,mixed>|object|string) $calculate
     */
    public static function getHashMap(string $map_key, callable $calculate, string $pool = 'default', float $beta = 1.0): array
    {
        if (isset(self::$redis[$pool])) {
            return self::redisMaybeRecompute(
                $map_key,
                recompute: function () use ($map_key, $calculate, $pool) {
                    $save = true; // Pass by reference
                    $res  = $calculate(null, $save);
                    if ($save) {
                        self::setHashMap($map_key, $res, $pool);
                    }
                    return $res;
                },
                no_recompute: fn () => self::$redis[$pool]->hGetAll($map_key),
                pool: $pool,
                beta: $beta,
            );
        } else {
            return self::get($map_key, $calculate, $pool, $beta);
        }
    }

    /**
     * Set the hashmap
     */
    public static function setHashMap(string $map_key, array $value, string $pool = 'default'): void
    {
        if (isset(self::$redis[$pool])) {
            if (empty($value)) {
                self::$redis[$pool]->del($map_key); // Redis doesn't support empty lists
            } else {
                self::$redis[$pool] // Ensure atomic
                    ->multi(Redis::MULTI)
                    ->del($map_key);
                foreach ($value as $field_key => $field_value) {
                    self::$redis[$pool]->hSet($map_key, (string) $field_key, $field_value);
                }
                self::$redis[$pool]->exec();
            }
        } else {
            self::set($map_key, $value, $pool);
        }
    }

    /**
     * Fetch the value(s) for key $key in the hashmap identified by
     * $map_key. If not found, use $calculate_map to calculate the
     * _entire_ hashmap (not just those in $key)
     */
    public static function getHashMapKey(string $map_key, string|array $key, callable $calculate_map, string $pool = 'default')
    {
        if (isset(self::$redis[$pool])) {
            $get = function () use ($key, $map_key, $pool) {
                if (\is_string($key)) {
                    return self::$redis[$pool]->hget($map_key, $key);
                } else {
                    return self::$redis[$pool]->hmget($map_key, $key);
                }
            };
            $res = $get();
            if (empty($res)) {
                self::setHashMap($map_key, $calculate_map(), $pool);
                $res = $get();
            }
            return $res;
        } else {
            $map = self::get($map_key, $calculate_map, $pool);
            return \is_string($key) ? ($map[$key] ?? false) : array_combine($key, array_map(fn ($k) => $map[$k] ?? false, $key));
        }
    }
}
