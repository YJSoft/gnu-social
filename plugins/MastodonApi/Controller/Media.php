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

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use App\Core\GSFile;
use App\Entity\Actor;
use App\Util\Common;
use Component\Attachment\Entity\ActorToAttachment;
use Component\Attachment\Entity\Attachment;
use Plugin\MastodonApi\Util\ApiException;
use Plugin\MastodonApi\Util\Present;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Attachments are sent before the note they're for
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Media
{
    /**
     * How long the description is kept until the note is sent
     */
    private const TTL = 24 * 3600;

    private static function cacheKey(Actor $actor, int $attachment_id): string
    {
        return "mastodon-api-media-{$actor->getId()}-{$attachment_id}";
    }

    private static function describe(Api $api, Attachment $attachment, string $default = ''): array
    {
        $key = self::cacheKey($api->actor(), $attachment->getId());
        if ($api->has('description')) {
            $description = trim($api->text('description') ?? '');
        } else {
            $description = Cache::get($key, fn () => $default);
        }
        $description = mb_substr($description, 0, 190);
        Cache::set($key, $description, ttl: self::TTL);
        return Present::attachment($attachment, $description === '' ? null : $description);
    }

    /**
     * Something that $actor uploaded, with its description
     *
     * @return array{Attachment, string}
     */
    public static function own(Actor $actor, string $id): array
    {
        $id = ctype_digit($id) && \strlen($id) < 10 ? (int) $id : 0;
        if (DB::count(ActorToAttachment::class, ['attachment_id' => $id, 'actor_id' => $actor->getId()]) === 0) {
            throw ApiException::notFound();
        }
        $attachment = DB::findOneBy(Attachment::class, ['id' => $id], return_null: true) ?? throw ApiException::notFound();
        return [$attachment, Cache::get(self::cacheKey($actor, $id), fn () => '')];
    }

    public static function upload(Api $api): array
    {
        $file = $api->getRequest()->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw ApiException::invalid("File can't be blank, or it's too large");
        }
        if ($file->getSize() > Common::getUploadLimit()) {
            throw ApiException::invalid('File is too large');
        }
        $actor = $api->actor();
        $actor->ensureCanParticipate();
        Event::handle('EnforceUserFileQuota', [$file->getSize(), $actor->getId()]);
        $attachment = GSFile::storeFileAsAttachment($file);
        $args       = ['attachment_id' => $attachment->getId(), 'actor_id' => $actor->getId()];
        if (DB::count(ActorToAttachment::class, $args) === 0) {
            DB::persist(ActorToAttachment::create($args));
        }
        DB::flush();
        return self::describe($api, $attachment);
    }

    public static function show(Api $api): array
    {
        return self::describe($api, self::own($api->actor(), $api->text('id'))[0]);
    }

    public static function update(Api $api): array
    {
        return self::show($api);
    }
}
