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

namespace Component\Moderation;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Modules\Component;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Component\Moderation\Controller as C;
use Component\Moderation\Entity\ActorIp;
use Component\Moderation\Entity\ActorModeration;
use Component\Moderation\Entity\ModerationLog;
use Component\Moderation\Entity\Report;
use Component\Subscription\Entity\ActorSubscription;
use DateTimeImmutable;
use Doctrine\ORM\QueryBuilder;
use EventResult;
use Plugin\DeleteNote\DeleteNote;
use Plugin\Favourite\Entity\NoteFavourite;
use Symfony\Component\HttpFoundation\Request;

/**
 * What moderators can do about accounts, ours and of other servers, as in Mastodon:
 *
 * - silence: only those who follow them see what they write
 * - suspend: ours can't log in; nothing of theirs is shown, and nothing from them is accepted. It can be undone
 * - delete: their notes are deleted, other servers are told, and so is the account. It can't be undone, and the
 *   name stays taken
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Moderation extends Component
{
    public const ACTIONS = ['silence', 'unsilence', 'suspend', 'unsuspend', 'delete', 'note'];

    private const IDS_KEY = 'moderation-actor-ids';

    /**
     * How often the same address of the same account is counted again
     */
    private const IP_EVERY = 600;

    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('moderation_accounts', '/moderation/accounts', [C\Accounts::class, 'list']);
        $r->connect('moderation_account', '/moderation/accounts/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}', [C\Accounts::class, 'show']);
        $r->connect('moderation_log', '/moderation/log', [C\Accounts::class, 'log']);
        $r->connect('moderation_reports', '/moderation/reports', [C\Reports::class, 'list']);
        $r->connect('moderation_report', '/moderation/reports/{report_id<\d+>}', [C\Reports::class, 'show']);
        $r->connect('report_note', '/object/note/{note_id<' . Note::PUBLIC_ID_REGEX . '>}/report', [C\Reports::class, 'reportNote']);
        $r->connect('report_actor', '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/report', [C\Reports::class, 'reportActor']);
        return Event::next;
    }

    /**
     * @param array<array{title: string, desc: string, url: string}> $links
     */
    public function onPopulateAdminLinks(array &$links): EventResult
    {
        $links[] = ['title' => _m('Accounts'), 'desc' => _m('Silence, suspend or delete accounts, and see where ours are used from'), 'url' => Router::url('moderation_accounts')];
        $links[] = ['title' => _m('Reports'), 'desc' => _m('{count} open. What people here and other servers reported', ['count' => self::openReports()]), 'url' => Router::url('moderation_reports')];
        return Event::next;
    }

    // What's decided

    /**
     * The ids of those who are suspended (or deleted) and of those who are silenced
     *
     * @return array{suspended: int[], silenced: int[]}
     */
    public static function ids(): array
    {
        return Cache::get(self::IDS_KEY, function () {
            $ids = ['suspended' => [], 'silenced' => []];
            foreach (DB::findBy(ActorModeration::class, []) as $m) {
                if ($m->getSuspended() || $m->getDeleted()) {
                    $ids['suspended'][] = $m->getActorId();
                } elseif ($m->getSilenced()) {
                    $ids['silenced'][] = $m->getActorId();
                }
            }
            return $ids;
        });
    }

    public static function isSuspended(Actor|LocalUser|int $actor): bool
    {
        return \in_array(\is_int($actor) ? $actor : $actor->getId(), self::ids()['suspended'], true);
    }

    public static function isSilenced(Actor|LocalUser|int $actor): bool
    {
        return \in_array(\is_int($actor) ? $actor : $actor->getId(), self::ids()['silenced'], true);
    }

    public static function get(Actor|int $actor): ?ActorModeration
    {
        return DB::findOneBy(ActorModeration::class, ['actor_id' => \is_int($actor) ? $actor : $actor->getId()], return_null: true);
    }

    /**
     * Whether $viewer gets to see what $author writes
     */
    public static function canSee(?Actor $viewer, int $author_id): bool
    {
        if (self::isSuspended($author_id)) {
            return false;
        }
        if (!self::isSilenced($author_id)) {
            return true;
        }
        return !\is_null($viewer) && ($viewer->getId() === $author_id
            || DB::count(ActorSubscription::class, ['subscriber_id' => $viewer->getId(), 'subscribed_id' => $author_id]) > 0);
    }

    // Making it so

    /**
     * Every list of notes leaves out those of the suspended, and those of the silenced for whoever doesn't follow them
     */
    public function onCollectionFilterNotes(QueryBuilder $qb): EventResult
    {
        $ids = self::ids();
        if ($ids['suspended'] !== []) {
            $qb->andWhere('note.actor_id NOT IN (:moderation_suspended)')->setParameter('moderation_suspended', $ids['suspended']);
        }
        if ($ids['silenced'] !== []) {
            $viewer = Common::actor();
            if (\is_null($viewer)) {
                $qb->andWhere('note.actor_id NOT IN (:moderation_silenced)');
            } else {
                $qb->andWhere('note.actor_id NOT IN (:moderation_silenced) OR note.actor_id = :moderation_viewer OR note.actor_id IN (SELECT moderation_sub.subscribed_id FROM ' . ActorSubscription::class . ' moderation_sub WHERE moderation_sub.subscriber_id = :moderation_viewer)')
                    ->setParameter('moderation_viewer', $viewer->getId());
            }
            $qb->setParameter('moderation_silenced', $ids['silenced']);
        }
        return Event::next;
    }

    /**
     * @param Note[] $notes
     */
    public function onFilterNoteList(?Actor $actor, array &$notes, Request $request): EventResult
    {
        $ids = self::ids();
        if ($ids['suspended'] !== [] || $ids['silenced'] !== []) {
            $notes = array_filter($notes, fn (Note $note) => self::canSee($actor, $note->getActorId()));
        }
        return Event::next;
    }

    /**
     * Their profile isn't shown, but other servers can still get what they need to check what we send about them
     */
    public static function ensureProfileShown(Actor $actor, Request $request): void
    {
        if (!self::isSuspended($actor)) {
            return;
        }
        $accept = $request->headers->get('accept') ?? '';
        if (str_contains($accept, 'activity+json') || str_contains($accept, 'ld+json')) {
            return;
        }
        throw new ClientException(self::get($actor)?->getDeleted() ? _m('This account was deleted.') : _m('This account is suspended.'), 410);
    }

    // Where ours are used from

    public function onSuccessfulLocalUserRegistration(Actor $actor, LocalUser $user): EventResult
    {
        self::recordIp($actor->getId(), 'register', force: true);
        return Event::next;
    }

    public static function recordIp(int $actor_id, string $use, bool $force = false): void
    {
        $ip = Common::getRequest()?->getClientIp();
        if (\is_null($ip) || \strlen($ip) > 45) {
            return;
        }
        $key = "moderation-ip-{$actor_id}-" . md5($ip);
        if (!$force && Cache::exists($key)) {
            return;
        }
        Cache::set($key, true, ttl: self::IP_EVERY);
        $now = new DateTimeImmutable();
        // Straight to the database, as it can happen at any point of a request, and be the only change in it
        DB::getConnection()->executeStatement(
            'INSERT INTO actor_ip (actor_id, ip, first_use, uses, first_seen, last_seen) VALUES (?, ?, ?, 1, ?, ?) '
            . 'ON CONFLICT (actor_id, ip) DO UPDATE SET uses = actor_ip.uses + 1, last_seen = EXCLUDED.last_seen',
            [$actor_id, $ip, $use, $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')],
        );
    }

    /**
     * @return ActorIp[]
     */
    public static function ipsOf(int $actor_id): array
    {
        return DB::findBy(ActorIp::class, ['actor_id' => $actor_id], order_by: ['last_seen' => 'DESC']);
    }

    /**
     * The other accounts used from the same addresses
     *
     * @param string[] $ips
     *
     * @return array<string, Actor[]> address => accounts
     */
    public static function sharingIps(int $actor_id, array $ips): array
    {
        if ($ips === []) {
            return [];
        }
        $shared = [];
        foreach (DB::dql('SELECT ip FROM ' . ActorIp::class . ' ip WHERE ip.ip IN (:ips) AND ip.actor_id <> :id', ['ips' => $ips, 'id' => $actor_id]) as $row) {
            $shared[$row->getIp()][] = Actor::getById($row->getActorId());
        }
        return $shared;
    }

    // Reports

    /**
     * Anyone logged in can report the notes of others, and their accounts
     *
     * @param array<array{title: string, classes: string, url: string}> $actions
     */
    public function onAddExtraNoteActions(Request $request, Note $note, array &$actions): EventResult
    {
        if (!\is_null($actor = Common::actor()) && $actor->getId() !== $note->getActorId()) {
            $actions[] = ['title' => _m('Report'), 'classes' => '', 'url' => Router::url('report_note', ['note_id' => $note->getUuid()])];
        }
        return Event::next;
    }

    /**
     * @param array<array{title: string, classes: string, url: string}> $actions
     */
    public function onAddProfileActions(Request $request, Actor $object, array &$actions): EventResult
    {
        if (!\is_null($actor = Common::actor()) && $actor->getId() !== $object->getId() && !self::isSuspended($object)) {
            $actions[] = ['title' => _m('Report'), 'classes' => 'remove-report', 'url' => Router::url('report_actor', ['actor_id' => $object->getId()])];
        }
        return Event::next;
    }

    public static function openReports(): int
    {
        return DB::count(Report::class, ['status' => 'open']);
    }

    /**
     * Made here, or sent by another server. Ours about someone of another server can also be sent there
     *
     * @param Note[] $notes
     */
    public static function report(Actor $reporter, Actor $target, array $notes, ?string $comment, bool $is_local = true, ?string $uri = null, bool $forward = false): Report
    {
        $now = new DateTimeImmutable();
        DB::persist($report = Report::create([
            'reporter_id' => $reporter->getId(),
            'target_id'   => $target->getId(),
            'note_ids'    => implode(',', array_map(fn (Note $n) => $n->getId(), $notes)) ?: null,
            'comment'     => trim($comment ?? '') ?: null,
            'uri'         => $uri,
            'is_local'    => $is_local,
            'status'      => 'open',
            'created'     => $now,
            'modified'    => $now,
        ]));
        DB::flush();
        if ($forward) {
            self::forward($report);
        }
        return $report;
    }

    /**
     * Send it to the server of who it's about, as ours rather than as who reported it, as in Mastodon
     */
    public static function forward(Report $report): void
    {
        $target = $report->getTarget();
        if ($report->getForwarded() || !$report->getIsLocal() || \is_null($target) || $target->getIsLocal()) {
            return;
        }
        Event::handle('ModerationForwardReport', [$report, $target, $report->getNotes()]);
        $report->setForwarded(true)->setModified(new DateTimeImmutable());
        DB::flush();
    }

    /**
     * A Flag from another server, about some of ours and their notes. What isn't about ours is left out, as it's up to
     * the server of who it's about. It may be about more than one of ours, which makes one report for each
     *
     * @param array<Actor|Note> $objects
     */
    public static function receiveFlag(Actor $sender, array $objects, ?string $content, ?string $uri): void
    {
        if (!\is_null($uri) && DB::count(Report::class, ['uri' => $uri]) > 0) {
            return; // Already got it
        }
        $targets = [];
        foreach ($objects as $object) {
            if ($object instanceof Actor && $object->getIsLocal()) {
                $targets[$object->getId()] ??= ['actor' => $object, 'notes' => []];
            } elseif ($object instanceof Note && $object->getIsLocal()) {
                $targets[$object->getActorId()] ??= ['actor' => $object->getActor(), 'notes' => []];
                $targets[$object->getActorId()]['notes'][] = $object;
            }
        }
        foreach ($targets as ['actor' => $actor, 'notes' => $notes]) {
            self::report($sender, $actor, $notes, $content, is_local: false, uri: $uri);
        }
    }

    public static function resolve(Report $report, ?Actor $moderator, ?string $resolution, bool $resolved = true): void
    {
        $report->setStatus($resolved ? 'resolved' : 'open')
            ->setResolvedBy($resolved ? $moderator?->getId() : null)
            ->setResolution(trim($resolution ?? '') ?: $report->getResolution())
            ->setModified(new DateTimeImmutable());
        DB::flush();
    }

    // What moderators do

    /**
     * @throws ClientException if it can't be done
     */
    public static function act(string $action, Actor $target, ?Actor $moderator, ?string $reason): void
    {
        if (!\in_array($action, self::ACTIONS, true)) {
            throw new ClientException(_m('Unknown action.'));
        }
        $state = self::get($target);
        if ($state?->getDeleted() && $action !== 'note') {
            throw new ClientException(_m('This account was already deleted.'));
        }
        if (!\is_null($moderator)) {
            if ($moderator->getId() === $target->getId()) {
                throw new ClientException(_m('You can\'t moderate your own account.'));
            }
            // As those who can moderate can only be moderated by those who can do more
            if ($target->getIsLocal() && $target->getRoles() >= $moderator->getRoles() && $action !== 'note') {
                throw new ClientException(_m('You can\'t moderate an account with the same or more permissions than yours.'));
            }
        }
        $reason = trim($reason ?? '') ?: null;

        match ($action) {
            'silence'   => self::set($target, silenced: true),
            'unsilence' => self::set($target, silenced: false),
            'suspend'   => self::set($target, suspended: true),
            'unsuspend' => self::set($target, suspended: false),
            'delete'    => self::delete($target, $moderator),
            'note'      => self::set($target, note: $reason),
        };
        DB::persist(ModerationLog::create([
            'moderator_id' => $moderator?->getId(),
            'target_id'    => $target->getId(),
            'action'       => $action,
            'reason'       => $reason,
            'created'      => new DateTimeImmutable(),
        ]));
        DB::flush();
        Cache::delete(self::IDS_KEY);
    }

    private static function set(Actor $target, ?bool $silenced = null, ?bool $suspended = null, ?bool $deleted = null, ?string $note = null): void
    {
        $state = self::get($target);
        if (\is_null($state)) {
            DB::persist($state = ActorModeration::create(['actor_id' => $target->getId(), 'created' => new DateTimeImmutable()]));
        }
        if (!\is_null($silenced)) {
            $state->setSilenced($silenced);
        }
        if (!\is_null($suspended)) {
            $state->setSuspended($suspended);
        }
        if (!\is_null($deleted)) {
            $state->setDeleted($deleted);
        }
        if (!\is_null($note)) {
            $state->setNote($note);
        }
        $state->setModified(new DateTimeImmutable());
        DB::flush();
        Cache::delete(self::IDS_KEY);
    }

    /**
     * For ours: their notes are deleted one by one, telling everyone who got each one, then all other servers are
     * told that the account is gone, and then it is. What's needed to sign that stays, as it's sent later, and so does
     * the name, so that no one else takes it.
     *
     * For those of other servers, what we have of theirs is deleted here, and nothing more is accepted from them
     */
    private static function delete(Actor $target, ?Actor $moderator): void
    {
        // Nothing new from them while it's done
        self::set($target, suspended: true);

        foreach (DB::findBy(Note::class, ['actor_id' => $target->getId()], order_by: ['id' => 'DESC']) as $note) {
            if ($target->getIsLocal() && class_exists(DeleteNote::class)) {
                DeleteNote::deleteNote($note, $target);
            } else {
                $note->delete(actor: $moderator ?? $target, source: 'moderation');
            }
            DB::flush();
        }

        if ($target->getIsLocal()) {
            Event::handle('ModerationLocalAccountDeleted', [$target]);
        }

        // Then the account itself
        foreach (DB::findBy(ActorSubscription::class, ['subscriber_id' => $target->getId()]) as $sub) {
            DB::remove($sub);
        }
        foreach (DB::findBy(ActorSubscription::class, ['subscribed_id' => $target->getId()]) as $sub) {
            DB::remove($sub);
        }
        if (class_exists(NoteFavourite::class)) {
            foreach (DB::findBy(NoteFavourite::class, ['actor_id' => $target->getId()]) as $fave) {
                DB::remove($fave);
            }
        }
        Event::handle('ModerationAccountDeleted', [$target]);
        DB::flush();
        // Straight to the database, as what we have may be a cached copy, whose changes wouldn't be saved
        $connection = DB::getConnection();
        $connection->update('actor', ['fullname' => null, 'bio' => null, 'homepage' => null, 'location' => null], ['id' => $target->getId()]);
        if ($target->getIsLocal()) {
            // So that it can't be used anymore, even if the suspension were undone by mistake
            $connection->update('local_user', ['password' => password_hash(bin2hex(random_bytes(32)), \PASSWORD_DEFAULT)], ['id' => $target->getId()]);
            foreach (LocalUser::cacheKeys($target->getId()) as $key) {
                Cache::delete($key);
            }
        }
        DB::flush();
        self::set($target, suspended: true, deleted: true);
        foreach ($target::cacheKeys($target->getId()) as $key) {
            if (\is_string($key)) {
                Cache::delete($key);
            }
        }
    }
}
