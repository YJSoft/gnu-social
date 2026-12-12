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
 * Common utility functions
 *
 * @package   GNUsocial
 * @category  Util
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace App\Util;

use function App\Core\I18n\_m;
use App\Core\I18n\I18n;
use App\Core\Router;
use App\Core\Security;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\Exception\NoLoggedInUser;
use App\Util\Exception\ServerException;
use Component\Language\Entity\Language;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation as RFCEmailValidation;
use Functional as F;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Yaml;

abstract class Common
{
    /**
     * A random (version 4) UUID
     */
    public static function uuid(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static array $defaults;
    private static ?array $config = null;
    public static function setupConfig(ContainerBagInterface $config)
    {
        $components     = $config->has('components') ? $config->get('components') : [];
        $plugins        = $config->has('plugins') ? $config->get('plugins') : [];
        self::$config   = array_merge_recursive($config->get('gnusocial'), ['components' => $components], ['plugins' => $plugins]);
        self::$defaults = $config->get('gnusocial_defaults');
        if ($config->has('kernel.secret')) {
            self::$secret = $config->get('kernel.secret');
        }
    }

    private static string $secret = '';

    /**
     * A key that only this site knows, different for each $purpose
     *
     * The secret has to be taken from here, as it's not in the environment while handling requests, see Security::harden
     */
    public static function deriveKey(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, self::$secret);
    }

    private static ?Request $request = null;
    public static function setRequest(Request $req)
    {
        self::$request = $req;
    }

    public static function getRequest(): ?Request
    {
        return self::$request;
    }

    public static function route()
    {
        return self::$request->attributes->get('_route');
    }

    public static function isRoute(string|array $routes)
    {
        return \in_array(self::route(), \is_array($routes) ? $routes : [$routes]);
    }

    /**
     * Access sysadmin's configuration preferences for GNU social
     * Returns value if exists, null if not set
     */
    public static function config(string $section, ?string $setting = null)
    {
        if (!\array_key_exists($section, self::$config)) {
            return null;
        } else {
            if ($setting !== null) {
                if (\array_key_exists($setting, self::$config[$section])) {
                    return self::$config[$section][$setting];
                } else {
                    return null;
                }
            } else {
                return self::$config[$section];
            }
        }
    }

    /**
     * Set sysadmin's configuration preferences for GNU social
     *
     * @param bool $transient keep this setting in memory only
     */
    public static function setConfig(string $section, string $setting, mixed $value, bool $transient = false): void
    {
        if ($transient) {
            self::$config[$section][$setting] = $value;
        } else {
            self::setConfigs([$section => [$setting => $value]]);
        }
    }

    /**
     * Same as `setConfig`, for many settings at once
     *
     * @param array<string, array<string, mixed>> $values by section and setting
     */
    public static function setConfigs(array $values): void
    {
        // Only touch the settings that changed, and replace the file atomically
        $file   = realpath(INSTALLDIR . '/social.local.yaml') ?: INSTALLDIR . '/social.local.yaml'; // It may be a link
        $locals = file_exists($file) ? (Yaml\Yaml::parseFile($file) ?? []) : [];
        foreach ($values as $section => $settings) {
            foreach ($settings as $setting => $value) {
                self::$config[$section][$setting] = $value;
                // Those of modules can also be here, which takes precedence
                unset($locals['parameters']['locals'][$section][$setting]);
                if (\array_key_exists($setting, self::$defaults[$section] ?? []) && self::$defaults[$section][$setting] === $value) {
                    unset($locals['parameters']['locals']['gnusocial'][$section][$setting]);
                } else {
                    $locals['parameters']['locals']['gnusocial'][$section][$setting] = $value;
                }
            }
            if (($locals['parameters']['locals']['gnusocial'][$section] ?? null) === []) {
                unset($locals['parameters']['locals']['gnusocial'][$section]);
            }
        }
        $yaml = (new Yaml\Dumper(indentation: 2))->dump($locals, inline: 8);
        if (!is_writable(\dirname($file))) { // Such as in docker, or in the packages of distributions
            if (@file_put_contents($file, $yaml, \LOCK_EX) === false) {
                throw new ServerException(_m('Could not write the configuration file.'));
            }
            self::invalidateContainer();
            return;
        }
        $temp = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($temp, $yaml) === false) {
            throw new ServerException(_m('Could not write the configuration file.'));
        }
        if (file_exists($file)) {
            chmod($temp, fileperms($file) & 0o777);
            copy($file, $file . '.orig');
            chmod($file . '.orig', fileperms($file) & 0o777);
        }
        rename($temp, $file);
        self::invalidateContainer();
    }

    /**
     * The configuration is part of the compiled container, which isn't checked for freshness in production, so
     * remove it in order for the next request to rebuild it
     */
    private static function invalidateContainer(): void
    {
        foreach (glob(INSTALLDIR . '/var/cache/' . ($_ENV['APP_ENV'] ?? 'prod') . '/App_Kernel*Container.php') ?: [] as $container) {
            if (\function_exists('opcache_invalidate')) {
                opcache_invalidate($container, force: true);
            }
            @unlink($container);
        }
    }

    public static function getConfigDefaults()
    {
        return self::$defaults;
    }

    public static function user(): ?LocalUser
    {
        // This returns the user stored in the session. We only use
        // LocalUser, but this is more generic and returns
        // UserInterface, so we need a type cast
        /** @var LocalUser */
        return Security::getUser();
    }

    public static function actor(): ?Actor
    {
        return self::user()?->getActor();
    }

    public static function userNickname(): ?string
    {
        return self::ensureLoggedIn()->getNickname();
    }

    public static function userId(): ?int
    {
        return self::ensureLoggedIn()->getId();
    }

    public static function ensureLoggedIn(?Request $request = null): LocalUser
    {
        if (\is_null($user = self::user())) {
            throw new NoLoggedInUser($request ?? self::getRequest());
        } else {
            return $user;
        }
    }

    /**
     * checks if user is logged in
     *
     * @return bool true if user is logged; false if it isn't
     */
    public static function isLoggedIn(): bool
    {
        return self::user() != null;
    }

    /**
     * Is the given string identical to a system path or route?
     * This could probably be put in some other class, but at
     * at the moment, only Nickname requires this functionality.
     */
    public static function isSystemPath(string $str): bool
    {
        try {
            $route = Router::match('/' . $str);
            return $route['is_system_path'] ?? true;
        } catch (ResourceNotFoundException $e) {
            return false;
        }
    }

    /**
     * A recursive `array_diff`, while PHP itself doesn't provide one
     *
     * @return mixed[]
     */
    public static function arrayDiffRecursive(mixed $array1, mixed $array2): array
    {
        $diff = [];
        foreach ($array1 as $key => $value) {
            if (\array_key_exists($key, $array2)) {
                if (\is_array($value)) {
                    $recursive_diff = static::arrayDiffRecursive($value, $array2[$key]);
                    if (\count($recursive_diff)) {
                        $diff[$key] = $recursive_diff;
                    }
                } else {
                    if ($value != $array2[$key]) {
                        $diff[$key] = $value;
                    }
                }
            } else {
                $diff[$key] = $value;
            }
        }
        return $diff;
    }

    /**
     * Remove keys from the _values_ of $keys from the array $from
     */
    public static function arrayRemoveKeys(array $from, array $keys, bool $strict = false)
    {
        return F\filter($from, fn ($_, $key) => !\in_array($key, $keys, $strict));
    }

    /**
     * An internal helper function that converts a $size from php.ini for
     * file size limit from the 'human-readable' shorthand into a int. If
     * $size is empty (the value is not set in php.ini), returns a default
     * value (3M)
     *
     * @return int the php.ini upload limit in machine-readable format
     */
    public static function sizeStrToInt(string|null $size): int
    {
        // `memory_limit` can be -1 and `post_max_size` can be 0
        // for unlimited. Consistency.
        if (!isset($size) || $size === '' || $size === '-1' || $size === '0') {
            $size = '3M';
        }

        $suffix = mb_substr($size, -1);
        $size   = (int) mb_substr($size, 0, -1);
        switch (mb_strtoupper($suffix)) {
            case 'P':
                $size *= 1024;
                // no break
            case 'T':
                $size *= 1024;
                // no break
            case 'G':
                $size *= 1024;
                // no break
            case 'M':
                $size *= 1024;
                // no break
            case 'K':
                $size *= 1024;
                break;
            default:
                if ($suffix >= '0' && $suffix <= '9') {
                    $size = (int) "{$size}{$suffix}";
                }
        }
        return $size;
    }

    /**
     * Uses `size_str_to_int()` to find the smallest value for uploads in php.ini
     */
    public static function getPreferredPhpUploadLimit(): int
    {
        return min(
            self::sizeStrToInt(\ini_get('post_max_size')),
            self::sizeStrToInt(\ini_get('upload_max_filesize')),
            self::sizeStrToInt(\ini_get('memory_limit')),
        );
    }

    /**
     * Uses common config 'attachments' 'file_quota' while respecting PreferredPhpUploadLimit
     */
    public static function getUploadLimit(): int
    {
        return min(
            self::getPreferredPhpUploadLimit(),
            self::config('attachments', 'file_quota'),
        );
    }

    /**
     * Clamps a value between 2 numbers
     *
     * @return float|int clamped value
     */
    public static function clamp(int|float $value, int|float $min, int|float $max): int|float
    {
        return min(max($value, $min), $max);
    }

    /**
     * If $ensure_secure is true, only allow https URLs to pass
     */
    public static function isValidHttpUrl(string $url, bool $ensure_secure = false)
    {
        // (if false, we use '?' in 'https?' to say the 's' is optional)
        $regex = $ensure_secure ? '/^https$/' : '/^https?$/';
        return filter_var($url, \FILTER_VALIDATE_URL) !== false
            && preg_match($regex, parse_url($url, \PHP_URL_SCHEME));
    }

    public static function isValidEmail(string $email): bool
    {
        return (new EmailValidator())->isValid($email, new RFCEmailValidation());
    }

    /**
     * Flatten an array of ['note' => note, 'replies' => [notes]] to an array of notes
     */
    public static function flattenNoteArray(array $a): array
    {
        $notes = [];
        foreach ($a as $n) {
            $notes[] = $n['note'];
            if (isset($n['replies'])) {
                $notes = array_merge($notes, static::flattenNoteArray($n['replies']));
            }
        }
        return $notes;
    }

    public static function currentLanguage(): Language
    {
        // Prefer the Actor's language, if set.
        $language = self::actor()?->getTopLanguage();
        if (!\is_null($language)) {
            return $language;
        }
        if (
            self::config('site', 'detect_language')
            && !\is_null(self::$request?->headers)
            && self::$request->headers->has('accept-language')
        ) {
            return Language::getByLocale(I18n::clientPreferredLanguage(self::$request->headers->get('accept-language')) ?: self::config('site', 'language'));
        }
        return Language::getByLocale(self::config('site', 'language'));
    }

    /**
     * Obviously, not meant to be used in regular code
     */
    public static function accessObjectPrivateProperty(object $obj, string $prop): mixed
    {
        $property = (new ReflectionClass($obj))->getProperty($prop);
        $property->setAccessible(true);
        return $property->getValue($obj);
    }
}
