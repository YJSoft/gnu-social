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
use function App\Core\I18n\_m;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use Component\Attachment\Entity\ActorToAttachment;
use Component\Collection\Collection;
use Component\Language\Entity\Language;
use Component\Notification\Entity\Attention;
use Component\Posting\Posting;
use Plugin\DeleteNote\DeleteNote;
use Plugin\Favourite\Entity\NoteFavourite;
use Plugin\Favourite\Favourite;
use Plugin\MastodonApi\Util\ApiException;
use Plugin\MastodonApi\Util\Id;
use Plugin\MastodonApi\Util\Present;
use Plugin\Poll\Entity\Poll;
use Plugin\Poll\Entity\PollResponse;
use Plugin\Poll\Poll as PollPlugin;
use Plugin\RepeatNote\Entity\NoteRepeat;
use Plugin\RepeatNote\RepeatNote;

/**
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Statuses
{
    private static function note(Api $api, string $name = 'id'): Note
    {
        $note = $api->find(Note::class, $name);
        return $note->isVisibleTo($api->actor()) ? $note : throw ApiException::notFound();
    }

    /**
     * What's acted upon is the original, even if it was found through a repeat
     */
    private static function original(Note $note): Note
    {
        $repeat = DB::findOneBy(NoteRepeat::class, ['note_id' => $note->getId()], return_null: true);
        return \is_null($repeat) ? $note : DB::findOneBy(Note::class, ['id' => $repeat->getRepeatOf()], return_null: true) ?? throw ApiException::notFound();
    }

    public static function show(Api $api): array
    {
        return Present::status(self::note($api), $api->actor());
    }

    public static function source(Api $api): array
    {
        $note = self::note($api);
        return ['id' => Id::of($note), 'text' => $note->getContent() ?? '', 'spoiler_text' => ''];
    }

    public static function create(Api $api): array
    {
        $actor = $api->actor();
        // Applications send the same one when they don't know if it arrived
        $key = $api->getRequest()->headers->get('Idempotency-Key');
        $key = \is_null($key) ? null : "mastodon-api-idempotency-{$actor->getId()}-" . hash('sha256', $key);
        if (!\is_null($key) && \is_int($id = Cache::get($key, fn () => false)) && !\is_null($note = DB::findOneBy(Note::class, ['id' => $id], return_null: true))) {
            return Present::status($note, $actor);
        }

        foreach (['poll' => 'Polls', 'scheduled_at' => 'Scheduled posts', 'quoted_status_id' => 'Quotes'] as $name => $what) {
            if (!empty($api->texts($name))) {
                throw ApiException::invalid("{$what} are not supported by this server's API");
            }
        }
        $text    = trim($api->text('status') ?? '');
        $warning = trim($api->text('spoiler_text') ?? '');
        $text    = $warning === '' ? $text : "{$warning}\n\n{$text}"; // There's nothing like it here
        $limit   = (int) Common::config('site', 'text_limit');
        if ($limit > 0 && mb_strlen($text) > $limit) {
            throw ApiException::invalid("Text character limit of {$limit} exceeded");
        }

        $attachments = [];
        foreach ($api->texts('media_ids') as $id) {
            $attachments[] = Media::own($actor, $id);
        }
        if ($text === '' && $attachments === []) {
            throw ApiException::invalid("Text can't be blank");
        }

        $parent = $api->text('in_reply_to_id') === null ? null : self::original(self::note($api, 'in_reply_to_id'));
        $scope  = match ($visibility = $api->text('visibility') ?? 'default') {
            'public'   => VisibilityScope::EVERYWHERE,
            'unlisted' => $parent?->getScope() === VisibilityScope::LOCAL ? VisibilityScope::LOCAL : VisibilityScope::EVERYWHERE,
            'local'    => VisibilityScope::LOCAL,
            'direct'   => VisibilityScope::ADDRESSEE,
            'default'  => Posting::defaultScope(),
            'private'  => throw ApiException::invalid('Followers-only posts are not supported by this server'), // Better than showing it to more people than expected
            default    => throw ApiException::invalid('Visibility is not included in the list'),
        };
        if ($scope === VisibilityScope::EVERYWHERE && Common::config('site', 'private')) {
            $scope = VisibilityScope::LOCAL;
        }

        $locale = $api->text('language');
        $locale = \is_null($locale) ? null : DB::findOneBy(Language::class, ['locale' => str_replace('-', '_', $locale)], return_null: true)?->getLocale();
        [, $note] = Posting::storeLocalNote(
            actor: $actor,
            content: $text,
            content_type: 'text/plain',
            locale: $locale ?? $actor->getTopLanguage()->getLocale(),
            scope: $scope,
            reply_to: $parent,
            processed_attachments: $attachments,
            source: 'api',
        );
        foreach ($attachments as [$attachment]) {
            $attachment->livesIncrementAndGet(); // It also has the one from when it was uploaded, in case it's used again
        }
        DB::flush();
        if (!\is_null($key)) {
            Cache::set($key, $note->getId(), ttl: 3600);
        }
        return Present::status($note, $actor);
    }

    public static function delete(Api $api): array
    {
        $note = self::note($api);
        if ($note->getActorId() !== $api->actor()->getId()) {
            throw ApiException::notFound();
        }
        $status = [...Present::status($note, $api->actor()), 'text' => $note->getContent() ?? ''];
        DeleteNote::deleteNote($note, $api->actor(), source: 'api');
        DB::flush();
        return $status;
    }

    public static function context(Api $api): array
    {
        $note      = self::original(self::note($api));
        $actor     = $api->actor();
        $ancestors = [];
        $seen      = [$note->getId()];
        for ($parent = $note->getReplyTo(); !\is_null($parent) && !\in_array($parent, $seen) && \count($seen) < 200; $parent = $ancestor->getReplyTo()) {
            $seen[]   = $parent;
            $ancestor = DB::findOneBy(Note::class, ['id' => $parent], return_null: true);
            if (\is_null($ancestor)) {
                break;
            }
            array_unshift($ancestors, $ancestor);
        }

        $replies = [];
        $qb      = Collection::noteQueryBuilder($actor, ['note.created' => 'ASC', 'note.id' => 'ASC'])
            ->andWhere('note.conversation_id = :conversation')->setParameter('conversation', $note->getConversationId())
            ->andWhere('note.id NOT IN (SELECT r.note_id FROM ' . NoteRepeat::class . ' r)')
            ->setMaxResults(1000);
        foreach ($qb->getQuery()->getResult() as $reply) {
            $replies[$reply->getReplyTo() ?? 0][] = $reply;
        }
        $descendants = [];
        $pending     = $replies[$note->getId()] ?? [];
        while ($pending !== [] && \count($descendants) < 1000) {
            $descendants[] = $reply = array_shift($pending);
            $pending       = [...($reply->getId() === $note->getId() ? [] : $replies[$reply->getId()] ?? []), ...$pending];
        }
        return [
            'ancestors'   => Present::statuses($ancestors, $actor, $api->getRequest()),
            'descendants' => Present::statuses($descendants, $actor, $api->getRequest()),
        ];
    }

    private static function actors(Api $api, string $class, string $column): array
    {
        $note = self::original(self::note($api));
        $qb   = Api::queryBuilder()->select('actor')->from(Actor::class, 'actor')
            ->where("actor.id IN (SELECT x.actor_id FROM {$class} x WHERE x.{$column} = :note)")->setParameter('note', $note->getId())
            ->orderBy('actor.id', 'DESC');
        return array_map(Present::account(...), $api->pageByOffset($qb));
    }

    public static function favouritedBy(Api $api): array
    {
        return self::actors($api, NoteFavourite::class, 'note_id');
    }

    public static function rebloggedBy(Api $api): array
    {
        return self::actors($api, NoteRepeat::class, 'repeat_of');
    }

    /**
     * Tell those who follow $actor, as the site does
     */
    private static function notify(Actor $actor, Activity $activity, string $reason): void
    {
        foreach ($actor->getSubscribers() as $subscriber) {
            $args = ['object_type' => Activity::schemaName(), 'object_id' => $activity->getId(), 'target_id' => $subscriber->getId()];
            if (DB::count(Attention::class, $args) === 0) {
                DB::persist(Attention::create($args));
            }
        }
        DB::flush();
        Event::handle('NewNotification', [$actor, $activity, $activity->getAttentionTargets(), $reason]);
    }

    public static function favourite(Api $api): array
    {
        $note     = self::original(self::note($api));
        $actor    = $api->actor();
        $activity = Favourite::favourNote($note->getId(), $actor->getId(), source: 'api');
        if (!\is_null($activity)) {
            self::notify($actor, $activity, _m('{actor_id} favoured note {note_id}.', ['{actor_id}' => $actor->getId(), '{note_id}' => $note->getId()]));
        }
        return Present::status($note, $actor);
    }

    public static function unfavourite(Api $api): array
    {
        $note     = self::original(self::note($api));
        $actor    = $api->actor();
        $activity = Favourite::unfavourNote($note->getId(), $actor->getId(), source: 'api');
        if (!\is_null($activity)) {
            self::notify($actor, $activity, _m('{actor_id} unfavoured note {note_id}.', ['{actor_id}' => $actor->getId(), '{note_id}' => $activity->getObjectId()]));
        }
        return Present::status($note, $actor);
    }

    public static function reblog(Api $api): array
    {
        $note  = self::original(self::note($api));
        $actor = $api->actor();
        if (!\in_array($note->getScope(), [VisibilityScope::EVERYWHERE, VisibilityScope::LOCAL])) {
            throw ApiException::invalid('Only public posts can be repeated');
        }
        $activity = RepeatNote::repeatNote($note, $actor->getId(), source: 'api');
        if (!\is_null($activity)) {
            DB::flush();
            Event::handle('NewNotification', [$actor, $activity, $activity->getAttentionTargets(), _m('{actor_id} repeated note {note_id}.', ['{actor_id}' => $actor->getId(), '{note_id}' => $note->getId()])]);
        }
        $repeat = DB::findOneBy(NoteRepeat::class, ['repeat_of' => $note->getId(), 'actor_id' => $actor->getId()]);
        return Present::status(DB::findOneBy(Note::class, ['id' => $repeat->getNoteId()]), $actor);
    }

    public static function unreblog(Api $api): array
    {
        $note  = self::original(self::note($api));
        $actor = $api->actor();
        if (DB::count(NoteRepeat::class, ['repeat_of' => $note->getId(), 'actor_id' => $actor->getId()]) > 0) {
            $activity = RepeatNote::unrepeatNote($note->getId(), $actor->getId(), source: 'api');
            DB::flush();
            Event::handle('NewNotification', [$actor, $activity, $activity->getAttentionTargets(), _m('{actor_id} unrepeated note {note_id}.', ['{actor_id}' => $actor->getId(), '{note_id}' => $note->getId()])]);
        }
        return Present::status($note, $actor);
    }

    private static function visiblePoll(Api $api): Poll
    {
        $poll = $api->find(Poll::class);
        return Note::getById($poll->getNoteId())->isVisibleTo($api->actor()) ? $poll : throw ApiException::notFound();
    }

    public static function poll(Api $api): array
    {
        return Present::poll(self::visiblePoll($api), $api->actor());
    }

    public static function vote(Api $api): array
    {
        $poll    = self::visiblePoll($api);
        $choices = $api->texts('choices');
        if (!PollPlugin::canVote($api->actor(), $poll)) {
            throw ApiException::invalid('You have already voted on this poll');
        }
        if (\count($choices) !== 1 || !ctype_digit($choices[0]) || !$poll->isValidSelection((int) $choices[0] + 1)) {
            throw ApiException::invalid('The chosen vote option does not exist');
        }
        DB::persist(PollResponse::create(['poll_id' => $poll->getId(), 'actor_id' => $api->actor()->getId(), 'selection' => (int) $choices[0] + 1]));
        DB::flush();
        return Present::poll($poll, $api->actor());
    }
}
