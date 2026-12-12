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

namespace Plugin\MastodonApi\Util;

use App\Core\DB;
use App\Core\Event;
use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Formatting;
use Component\Attachment\Entity\Attachment;
use Component\Attachment\Entity\AttachmentToNote;
use Component\Subscription\Entity\ActorSubscription;
use DateTimeInterface;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubQuote;
use Plugin\Cover\Entity\Cover;
use Plugin\CustomEmoji\Entity\CustomEmoji;
use Plugin\CustomEmoji\Util\Emojis;
use Plugin\Favourite\Entity\NoteFavourite;
use Plugin\Poll\Entity\Poll;
use Plugin\Poll\Entity\PollResponse;
use Plugin\RepeatNote\Entity\NoteRepeat;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Our entities, as Mastodon describes them
 *
 * @see https://docs.joinmastodon.org/entities/
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Present
{
    private static function absolute(string $url): string
    {
        return str_starts_with($url, '/') ? rtrim(Router::url('root', type: Router::ABSOLUTE_URL), '/') . $url : $url;
    }

    private static function date(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d\TH:i:s.000\Z');
    }

    private static function html(?string $html): string
    {
        // Links to hashtags, for instance, are relative to this site
        return preg_replace('%(<[^>]*\s(?:href|src)=")/(?!/)%', '$1' . Router::url('root', type: Router::ABSOLUTE_URL), $html ?? '');
    }

    public static function acct(Actor $actor): string
    {
        return $actor->getIsLocal() ? $actor->getNickname() : $actor->getNickname() . '@' . parse_url($actor->getUri(), \PHP_URL_HOST);
    }

    public static function account(Actor $actor): array
    {
        $ap_actor = $actor->getIsLocal() ? null : DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()], return_null: true);
        $avatar   = self::absolute($actor->getAvatarUrl('big'));
        $cover    = $actor->getIsLocal() && DB::count(Cover::class, ['actor_id' => $actor->getId()]) > 0
            ? Router::url('cover', ['nickname' => $actor->getNickname()], Router::ABSOLUTE_URL)
            : '';
        $fields = array_map(fn (array $field) => [
            'name'        => $field['name'] ?? '',
            'value'       => isset($field['href']) ? '<a href="' . htmlspecialchars($field['href']) . '" rel="nofollow noopener">' . htmlspecialchars($field['value'] ?? '') . '</a>' : htmlspecialchars($field['value'] ?? ''),
            'verified_at' => null,
        ], json_decode($ap_actor?->getFields() ?? '[]', true) ?? []);
        if ($actor->getIsLocal() && !empty($homepage = $actor->getHomepage()) && Common::isValidHttpUrl($homepage)) {
            $fields[] = ['name' => 'Homepage', 'value' => '<a href="' . htmlspecialchars($homepage) . '" rel="me nofollow noopener">' . htmlspecialchars($homepage) . '</a>', 'verified_at' => null];
        }
        $last = DB::findBy(Note::class, ['actor_id' => $actor->getId()], order_by: ['created' => 'DESC'], limit: 1)[0] ?? null;
        return [
            'id'               => Id::of($actor),
            'username'         => $actor->getNickname(),
            'acct'             => self::acct($actor),
            'display_name'     => $actor->getBestName(),
            'locked'           => false,
            'bot'              => $actor->getType() === Actor::BOT,
            'discoverable'     => true,
            'indexable'        => false,
            'group'            => $actor->isGroup(),
            'created_at'       => self::date($actor->getCreated()),
            'note'             => $actor->getIsLocal() ? Formatting::renderPlainText($actor->getBio() ?? '') : self::html($actor->getBio()),
            'url'              => $ap_actor?->getUrl() ?? $actor->getUrl(),
            'uri'              => $actor->getUri(),
            'avatar'           => $avatar,
            'avatar_static'    => $avatar,
            'header'           => $cover,
            'header_static'    => $cover,
            'followers_count'  => $actor->getSubscribersCount(),
            'following_count'  => $actor->getSubscribedCount(),
            'statuses_count'   => DB::count(Note::class, ['actor_id' => $actor->getId()]),
            'last_status_at'   => $last?->getCreated()->format('Y-m-d'),
            'hide_collections' => false,
            'noindex'          => false,
            'emojis'           => self::emojis(Emojis::find($actor, $actor->getBestName(), $actor->getBio())),
            'roles'            => [],
            'fields'           => $fields,
        ];
    }

    /**
     * @param CustomEmoji[] $emojis
     */
    public static function emojis(array $emojis): array
    {
        return array_values(array_map(fn (CustomEmoji $emoji) => [
            'shortcode'         => $emoji->getShortcode(),
            'url'               => $url = $emoji->getImageUrl(Router::ABSOLUTE_URL),
            'static_url'        => $url,
            'visible_in_picker' => true,
            'category'          => $emoji->getCategory(),
        ], $emojis));
    }

    public static function relationship(Actor $actor, Actor $other): array
    {
        $follows = fn (Actor $one, Actor $another): bool => DB::count(ActorSubscription::class, ['subscriber_id' => $one->getId(), 'subscribed_id' => $another->getId()]) > 0;
        return [
            'id'                   => Id::of($other),
            'following'            => $follows($actor, $other),
            'showing_reblogs'      => true,
            'notifying'            => false,
            'languages'            => null,
            'followed_by'          => $follows($other, $actor),
            'blocking'             => $actor->hasBlocked($other),
            'blocked_by'           => false,
            'muting'               => false,
            'muting_notifications' => false,
            'muting_expires_at'    => null,
            'requested'            => false,
            'requested_by'         => false,
            'domain_blocking'      => false,
            'endorsed'             => false,
            'note'                 => '',
        ];
    }

    /**
     * Those that $actor can and wants to see
     *
     * @param Note[] $notes
     */
    public static function statuses(array $notes, ?Actor $actor, Request $request): array
    {
        $shown = []; // What's repeated, in the case of repeats
        foreach ($notes as $i => $note) {
            $repeat    = NoteRepeat::isNoteRepeat($note) ? DB::findOneBy(NoteRepeat::class, ['note_id' => $note->getId()], return_null: true) : null;
            $shown[$i] = \is_null($repeat) ? $note : DB::findOneBy(Note::class, ['id' => $repeat->getRepeatOf()], return_null: true);
        }
        $allowed = array_filter($shown, fn (?Note $note) => $note?->isVisibleTo($actor) ?? false);
        $allowed = array_values(array_combine(array_map(fn (Note $note) => $note->getId(), $allowed), $allowed));
        Event::handle('FilterNoteList', [$actor, &$allowed, $request]);
        $ids    = array_map(fn (Note $note) => $note->getId(), $allowed);
        $result = [];
        foreach ($notes as $i => $note) {
            if (\in_array($shown[$i]?->getId(), $ids) && $note->isVisibleTo($actor)) {
                $result[] = self::status($note, $actor);
            }
        }
        return $result;
    }

    public static function status(Note $note, ?Actor $actor, bool $with_quote = true): array
    {
        $id       = $note->getId();
        $author   = $note->getActor();
        $repeat   = NoteRepeat::isNoteRepeat($note) ? DB::findOneBy(NoteRepeat::class, ['note_id' => $id], return_null: true) : null;
        $original = \is_null($repeat) ? null : DB::findOneBy(Note::class, ['id' => $repeat->getRepeatOf()], return_null: true);
        $parent   = \is_null($note->getReplyTo()) ? null : DB::findOneBy(Note::class, ['id' => $note->getReplyTo()], return_null: true);
        $targets  = $note->getAttentionTargets();
        // The title of other kinds of notes is just that
        $warning = $note->getType() === 'note' && !$note->getIsLocal() ? $note->getTitle() ?? '' : '';
        $content = self::html($note->getRendered());
        if ($warning === '' && !empty($note->getTitle())) {
            $content = '<p><strong>' . htmlspecialchars($note->getTitle()) . "</strong></p>{$content}";
        }
        try {
            $uri = ActivityPub::getUriByObject($note);
        } catch (Throwable) {
            $uri = $note->getUrl(); // Repeats from other servers don't have one
        }
        $is_mine = !\is_null($actor) && $author->getId() === $actor->getId();

        return [
            'id'                     => Id::of($note),
            'created_at'             => self::date($note->getCreated()),
            'in_reply_to_id'         => \is_null($parent) ? null : Id::of($parent),
            'in_reply_to_account_id' => \is_null($parent) ? null : Id::of($parent->getActor()),
            'sensitive'              => $warning !== '',
            'spoiler_text'           => $warning,
            'visibility'             => match ($note->getScope()) {
                VisibilityScope::EVERYWHERE                         => 'public',
                VisibilityScope::LOCAL                              => 'unlisted',
                VisibilityScope::COLLECTION, VisibilityScope::GROUP => 'private',
                default                                             => 'direct',
            },
            'language'         => $note->getLanguageLocale(),
            'uri'              => $uri            ?? Router::url('note_view', ['note_id' => $note->getUuid()], Router::ABSOLUTE_URL),
            'url'              => $note->getUrl() ?? Router::url('note_view', ['note_id' => $note->getUuid()], Router::ABSOLUTE_URL),
            'replies_count'    => $note->getRepliesCount(),
            'reblogs_count'    => DB::count(NoteRepeat::class, ['repeat_of' => $id]),
            'favourites_count' => DB::count(NoteFavourite::class, ['note_id' => $id]),
            'quotes_count'     => DB::count(ActivitypubQuote::class, ['quoted_id' => $id]),
            'edited_at'        => null,
            'favourited'       => !\is_null($actor) && DB::count(NoteFavourite::class, ['note_id' => $id, 'actor_id' => $actor->getId()]) > 0,
            'reblogged'        => !\is_null($actor) && DB::count(NoteRepeat::class, ['repeat_of' => $id, 'actor_id' => $actor->getId()])  > 0,
            'muted'            => false,
            'bookmarked'       => false,
            'pinned'           => false,
            'content'          => \is_null($original) ? $content : '',
            'filtered'         => [],
            'reblog'           => \is_null($original) ? null : self::status($original, $actor),
            ...($is_mine ? ['application' => null] : []),
            'account'           => self::account($author),
            'media_attachments' => \is_null($original) ? self::noteAttachments($note) : [],
            'mentions'          => \is_null($original) ? array_values(array_map(fn (Actor $target) => [
                'id'       => Id::of($target),
                'username' => $target->getNickname(),
                'url'      => $target->getUrl(),
                'acct'     => self::acct($target),
            ], array_filter($targets, fn (Actor $target) => !$target->isGroup()))) : [],
            'tags'   => array_map(fn ($tag) => ['name' => $tag->getTag(), 'url' => $tag->getUrl(type: Router::ABSOLUTE_URL)], $note->getTags()),
            'emojis' => \is_null($original) ? self::emojis(Emojis::find($note, $note->getTitle(), $note->getRendered())) : [],
            'card'   => null,
            'poll'   => \is_null($original) ? self::notePoll($note, $actor) : null,
            'quote'  => $with_quote && \is_null($original) ? self::quote($note, $actor) : null,
        ];
    }

    private static function quote(Note $note, ?Actor $actor): ?array
    {
        $quoted = $note->getIsLocal() ? null : ActivitypubQuote::getByNoteId($note->getId())?->getQuoted();
        return \is_null($quoted) || !$quoted->isVisibleTo($actor)
            ? null
            : ['state' => 'accepted', 'quoted_status' => self::status($quoted, $actor, with_quote: false)];
    }

    private static function noteAttachments(Note $note): array
    {
        $result = [];
        foreach ($note->getAttachments() as $attachment) {
            $title    = DB::findOneBy(AttachmentToNote::class, ['attachment_id' => $attachment->getId(), 'note_id' => $note->getId()], return_null: true)?->getTitle();
            $result[] = self::attachment($attachment, $title, $note);
        }
        return $result;
    }

    public static function attachment(Attachment $attachment, ?string $description, ?Note $note = null): array
    {
        $kind = explode('/', $attachment->getMimetype() ?? '')[0];
        $url  = \is_null($note) ? null : $attachment->getUrl($note);
        $size = \is_null($attachment->getWidth()) || empty($attachment->getHeight()) ? null : [
            'width'  => $attachment->getWidth(),
            'height' => $attachment->getHeight(),
            'size'   => $attachment->getWidth() . 'x' . $attachment->getHeight(),
            'aspect' => $attachment->getWidth() / $attachment->getHeight(),
        ];
        return [
            'id'          => (string) $attachment->getId(),
            'type'        => \in_array($kind, ['image', 'video', 'audio']) ? $kind : 'unknown',
            'url'         => $url,
            'preview_url' => \is_null($note) || $kind !== 'image' ? $url : self::absolute($attachment->getThumbnailUrl($note, 'medium')),
            'remote_url'  => null,
            'meta'        => \is_null($size) ? (object) [] : ['original' => $size],
            'description' => $description,
            'blurhash'    => null,
        ];
    }

    private static function notePoll(Note $note, ?Actor $actor): ?array
    {
        $poll = DB::findOneBy(Poll::class, ['note_id' => $note->getId()], return_null: true);
        return \is_null($poll) ? null : self::poll($poll, $actor);
    }

    public static function poll(Poll $poll, ?Actor $actor): array
    {
        $results = $poll->getResults();
        $mine    = \is_null($actor) ? [] : DB::findBy(PollResponse::class, ['poll_id' => $poll->getId(), 'actor_id' => $actor->getId()]);
        return [
            'id'           => Id::of($poll),
            'expires_at'   => null,
            'expired'      => false,
            'multiple'     => false,
            'votes_count'  => $results['total'],
            'voters_count' => $results['total'],
            'options'      => array_map(fn (array $option) => ['title' => $option['option'], 'votes_count' => $option['votes']], $results['options']),
            'emojis'       => [],
            'voted'        => $mine !== [],
            'own_votes'    => array_map(fn (PollResponse $response) => $response->getSelection() - 1, $mine),
        ];
    }
}
