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

namespace Plugin\MastodonApi\Controller;

use App\Core\ActorLocalRoles;
use App\Core\DB;
use App\Core\Event;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use Plugin\CustomEmoji\Entity\CustomEmoji;
use Plugin\MastodonApi\Util\Present;

/**
 * About this site
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Instance
{
    /**
     * Applications use it to know what they can ask for. Later ones have things that this doesn't
     */
    private const VERSION = '4.2.0 (compatible; GNU social ' . GNUSOCIAL_VERSION . ')';

    /**
     * Anything but what's in these can also be attached, but applications use it to know what to show in their galleries
     */
    private static function configuration(): array
    {
        $limit = Common::getUploadLimit();
        $types = array_keys(Common::config('attachments', 'supported') ?: []);
        return [
            'urls'              => ['streaming' => self::streaming() ?? ''],
            'accounts'          => ['max_featured_tags' => 0, 'max_pinned_statuses' => 0],
            'statuses'          => ['max_characters' => (int) Common::config('site', 'text_limit') ?: 100_000, 'max_media_attachments' => 16, 'characters_reserved_per_url' => 0],
            'media_attachments' => [
                'supported_mime_types'   => array_values(array_filter($types, fn (mixed $type) => \is_string($type) && str_contains($type, '/'))) ?: ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm', 'audio/mpeg', 'audio/ogg'],
                'image_size_limit'       => $limit,
                'image_matrix_limit'     => 100_000_000,
                'video_size_limit'       => $limit,
                'video_frame_rate_limit' => 120,
                'video_matrix_limit'     => 100_000_000,
                'description_limit'      => 190,
            ],
            'polls'       => ['max_options' => 0, 'max_characters_per_option' => 0, 'min_expiration' => 300, 'max_expiration' => 2_629_746],
            'translation' => ['enabled' => false],
            'vapid'       => ['public_key' => ''],
        ];
    }

    private static function streaming(): ?string
    {
        /** @var ?string $url */
        $url = null;
        Event::handle('GetStreamingUrl', [&$url]);
        return $url;
    }

    private static function contact(): array
    {
        $operator = null;
        foreach (DB::findBy(Actor::class, ['is_local' => true, 'type' => Actor::PERSON], order_by: ['id' => 'ASC'], limit: 50) as $actor) {
            if (($actor->getRoles() & ActorLocalRoles::OPERATOR) !== 0) {
                $operator = $actor;
                break;
            }
        }
        return [(string) Common::config('site', 'email'), \is_null($operator) ? null : Present::account($operator)];
    }

    private static function registrations(): bool
    {
        return !Common::config('site', 'closed') && !Common::config('site', 'private');
    }

    public static function v1(Api $api): array
    {
        [$email, $account] = self::contact();
        return [
            'uri'               => Common::config('site', 'server'),
            'title'             => Common::config('site', 'name'),
            'short_description' => '',
            'description'       => '',
            'email'             => $email,
            'version'           => self::VERSION,
            'urls'              => (object) (\is_null($url = self::streaming()) ? [] : ['streaming_api' => $url]),
            'stats'             => [
                'user_count'   => DB::count(LocalUser::class, []),
                'status_count' => DB::count(Note::class, ['is_local' => true]),
                'domain_count' => 0,
            ],
            'thumbnail'         => null,
            'languages'         => [Common::config('site', 'language') ?: 'en'],
            'registrations'     => self::registrations(),
            'approval_required' => false,
            'invites_enabled'   => false,
            'configuration'     => self::configuration(),
            'contact_account'   => $account,
            'rules'             => [],
        ];
    }

    public static function v2(Api $api): array
    {
        [$email, $account] = self::contact();
        return [
            'domain'        => Common::config('site', 'server'),
            'title'         => Common::config('site', 'name'),
            'version'       => self::VERSION,
            'source_url'    => 'https://github.com/YJSoft/gnu-social',
            'description'   => '',
            'usage'         => ['users' => ['active_month' => DB::count(LocalUser::class, [])]],
            'thumbnail'     => ['url' => Router::url('avatar_default', ['size' => 'big'], Router::ABSOLUTE_URL)],
            'icon'          => [],
            'languages'     => [Common::config('site', 'language') ?: 'en'],
            'configuration' => self::configuration(),
            'registrations' => ['enabled' => self::registrations(), 'approval_required' => false, 'message' => null, 'url' => Router::url('security_register', type: Router::ABSOLUTE_URL)],
            'contact'       => ['email' => $email, 'account' => $account],
            'rules'         => [],
        ];
    }

    public static function preferences(Api $api): array
    {
        return [
            'posting:default:visibility' => Common::config('site', 'private') ? 'unlisted' : 'public',
            'posting:default:sensitive'  => false,
            'posting:default:language'   => $api->actor()->getTopLanguage()->getLocale(),
            'reading:expand:media'       => 'default',
            'reading:expand:spoilers'    => false,
        ];
    }

    public static function customEmojis(Api $api): array
    {
        return Present::emojis(CustomEmoji::getLocal());
    }

    public static function nothing(Api $api): array
    {
        return [];
    }
}
