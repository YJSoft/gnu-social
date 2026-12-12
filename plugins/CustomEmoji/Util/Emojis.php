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

namespace Plugin\CustomEmoji\Util;

use ActivityPhp\Type\AbstractObject;
use App\Core\DB;
use App\Core\HTTPClient;
use App\Core\Log;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use DateTime;
use DateTimeInterface;
use Exception;
use Plugin\CustomEmoji\Entity\CustomEmoji;
use Plugin\RepeatNote\Entity\NoteRepeat;
use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Throwable;

/**
 * Find the custom emojis in a text, and get those of other servers
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Emojis
{
    /**
     * Those of other servers. Ours are more limited, as not everyone supports the rest
     */
    private const SHORTCODE = '[A-Za-z0-9_+-]{1,128}';

    /**
     * How many of them we get from a single note or profile
     */
    private const MAX_PER_OBJECT = 64;

    /**
     * What server the emojis in something are from
     */
    public static function host(Actor|Note $of): string
    {
        if ($of instanceof Note) {
            $actor = $of->getActor();
            if ($actor->getIsLocal() && NoteRepeat::isNoteRepeat($of)) {
                // A copy of what someone else wrote
                $repeat   = DB::findOneBy(NoteRepeat::class, ['note_id' => $of->getId()], return_null: true);
                $original = \is_null($repeat) ? null : DB::findOneBy(Note::class, ['id' => $repeat->getRepeatOf()], return_null: true);
                $actor    = $original?->getActor() ?? $actor;
            }
        } else {
            $actor = $of;
        }
        return $actor->getIsLocal() ? CustomEmoji::LOCAL : self::hostOf($actor->getUri());
    }

    public static function hostOf(string $uri): string
    {
        return mb_strtolower(parse_url($uri, \PHP_URL_HOST) ?: throw new RuntimeException("{$uri} has no host"));
    }

    /**
     * Those that are in any of the texts
     *
     * @return array<string, CustomEmoji> by shortcode
     */
    public static function find(Actor|Note|string $of, ?string ...$texts): array
    {
        // What's between them is checked as well, as the colon that ends one may be where another starts
        preg_match_all('/:(' . self::SHORTCODE . ')(?=:)/', implode("\n", $texts), $matches);
        if ($matches[1] === []) {
            return [];
        }
        $result = [];
        $host   = \is_string($of) ? $of : self::host($of);
        foreach (DB::findBy(CustomEmoji::class, ['host' => $host, 'shortcode' => array_values(array_unique($matches[1]))]) as $emoji) {
            $result[$emoji->getShortcode()] = $emoji;
        }
        return $result;
    }

    /**
     * Put the images in some HTML that's already safe
     */
    public static function render(string $html, Actor|Note|string $of): string
    {
        $emojis = self::find($of, $html);
        if ($emojis === []) {
            return $html;
        }
        $images = [];
        foreach ($emojis as $shortcode => $emoji) {
            $images[":{$shortcode}:"] = '<img class="custom-emoji" src="' . htmlspecialchars($emoji->getImageUrl()) . "\" alt=\":{$shortcode}:\" title=\":{$shortcode}:\" loading=\"lazy\" draggable=\"false\">";
        }
        $result = '';
        $code   = 0;
        // The odd ones are tags
        foreach (preg_split('/(<[^>]*>)/', $html, flags: \PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
            if ($i % 2 === 1) {
                if (preg_match('%^<(/?)(?:code|pre)\b%i', $part, $match) === 1) {
                    $code += $match[1] === '' ? 1 : -1;
                }
            } elseif ($code === 0) {
                $part = strtr($part, $images);
            }
            $result .= $part;
        }
        return $result;
    }

    /**
     * Keep a copy of the emojis that come with a note or an actor of another server
     *
     * @param string $host who sent it, and has been checked. It can only change its own
     */
    public static function import(string $host, AbstractObject $object): void
    {
        $tags = $object->has('tag') ? $object->get('tag') : null;
        if ($tags instanceof AbstractObject || (\is_array($tags) && isset($tags['type']))) {
            $tags = [$tags];
        }
        $found = [];
        foreach (\is_array($tags) ? $tags : [] as $tag) {
            $tag = $tag instanceof AbstractObject ? $tag->toArray() : $tag;
            if (!\is_array($tag) || ($tag['type'] ?? null) !== 'Emoji' || !\is_string($tag['name'] ?? null)) {
                continue;
            }
            $shortcode = trim($tag['name'], ':');
            $icon      = $tag['icon'] ?? null;
            $icon      = \is_array($icon) ? ($icon[0] ?? $icon) : $icon;
            $url       = \is_array($icon) ? ($icon['url'] ?? null) : $icon;
            $url       = \is_array($url) ? ($url['href'] ?? $url[0] ?? null) : $url;
            if (preg_match('/^' . self::SHORTCODE . '$/D', $shortcode) === 1 && \is_string($url) && Common::isValidHttpUrl($url)) {
                $found[$shortcode] = [$url, $tag['updated'] ?? null];
            }
            if (\count($found) === self::MAX_PER_OBJECT) {
                break;
            }
        }
        if ($found === []) {
            return;
        }

        $shortcodes = array_map('strval', array_keys($found)); // Those that are numbers were converted
        foreach (DB::findBy(CustomEmoji::class, ['host' => $host, 'shortcode' => $shortcodes]) as $known) {
            [$url, $updated] = $found[$known->getShortcode()];
            if ($known->getUrl() === $url && !self::isNewer($updated, $known->getModified()) && is_file(CustomEmoji::path($known->getFilename()))) {
                unset($found[$known->getShortcode()]);
            }
        }

        // All at the same time, so that a slow server only makes us wait once
        $max_size  = Common::config('customemoji', 'max_size');
        $failed    = fn (string $url, Throwable $e) => Log::info("CustomEmoji: Couldn't get {$url}: {$e->getMessage()}");
        $responses = [];
        foreach ($found as $shortcode => [$url]) {
            try {
                $responses[$shortcode] = HTTPClient::get($url, [
                    'headers'     => ['Accept' => 'image/*'],
                    'on_progress' => function (int $downloaded, int $size) use ($max_size): void {
                        if (max($downloaded, $size) > $max_size) {
                            throw new RuntimeException('The image is too large');
                        }
                    },
                ]);
            } catch (HttpClientException $e) {
                $failed($url, $e); // Such as when it has no address, or it's one of our network
            }
        }
        foreach ($responses as $shortcode => $response) {
            [$url] = $found[$shortcode];
            try {
                CustomEmoji::store($host, (string) $shortcode, $response->getContent(), $url);
            } catch (HttpClientException|RuntimeException $e) {
                // Its name is shown instead. It'll be tried again the next time that someone uses it
                $failed($url, $e);
            }
        }
    }

    private static function isNewer(mixed $updated, DateTimeInterface $than): bool
    {
        if (!\is_string($updated)) {
            return false;
        }
        try {
            $updated = new DateTime($updated);
        } catch (Exception) {
            return false;
        }
        return $updated > $than && $updated <= new DateTime();
    }

    /**
     * How they're sent to other servers
     *
     * @param CustomEmoji[] $emojis
     */
    public static function toTags(array $emojis): array
    {
        return array_values(array_map(fn (CustomEmoji $emoji) => [
            'type'    => 'Emoji',
            'id'      => Router::url('custom_emoji', ['filename' => $emoji->getFilename()], Router::ABSOLUTE_URL) . "#{$emoji->getShortcode()}",
            'name'    => ":{$emoji->getShortcode()}:",
            'updated' => $emoji->getModified()->format(DateTimeInterface::RFC3339),
            'icon'    => ['type' => 'Image', 'mediaType' => $emoji->getMimetype(), 'url' => $emoji->getImageUrl(Router::ABSOLUTE_URL)],
        ], $emojis));
    }
}
