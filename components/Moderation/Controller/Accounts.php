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

namespace Component\Moderation\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\NotFoundException;
use App\Util\Exception\RedirectException;
use Component\Moderation\Entity\ActorIp;
use Component\Moderation\Entity\ActorModeration;
use Component\Moderation\Entity\ModerationLog;
use Component\Moderation\Moderation;
use Component\Subscription\Entity\ActorSubscription;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where moderators find accounts, see what's known about them, and act on them
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Accounts extends Controller
{
    private const PER_PAGE = 50;

    public function list(Request $request): array
    {
        $this->denyAccessUnlessGranted('ROLE_MODERATOR');
        $q      = trim($this->string('q') ?? '');
        $origin = \in_array($o = $this->string('origin'), ['local', 'remote'], true) ? $o : 'all';
        $status = \in_array($s = $this->string('status'), ['silenced', 'suspended', 'deleted'], true) ? $s : 'all';
        $page   = max($this->int('page') ?? 1, 1);

        $qb = DB::createQueryBuilder()->select('actor')->from(Actor::class, 'actor')
            ->leftJoin(ActorModeration::class, 'm', Join::WITH, 'm.actor_id = actor.id')
            ->orderBy('actor.id', 'DESC');
        if ($q !== '') {
            if (filter_var($q, \FILTER_VALIDATE_IP) !== false) {
                $qb->andWhere('actor.id IN (SELECT ip.actor_id FROM ' . ActorIp::class . ' ip WHERE ip.ip = :q)')->setParameter('q', $q);
            } else {
                $qb->andWhere('LOWER(actor.nickname) LIKE :q OR LOWER(actor.fullname) LIKE :q')->setParameter('q', '%' . mb_strtolower(ltrim($q, '@')) . '%');
            }
        }
        if ($origin !== 'all') {
            $qb->andWhere('actor.is_local = :local')->setParameter('local', $origin === 'local');
        }
        match ($status) {
            'silenced'  => $qb->andWhere('m.silenced = true AND m.suspended = false AND m.deleted = false'),
            'suspended' => $qb->andWhere('m.suspended = true AND m.deleted = false'),
            'deleted'   => $qb->andWhere('m.deleted = true'),
            default     => null,
        };
        $qb->setFirstResult(self::PER_PAGE * ($page - 1))->setMaxResults(self::PER_PAGE + 1);
        $actors   = $qb->getQuery()->getResult();
        $has_more = \count($actors) > self::PER_PAGE;
        $actors   = \array_slice($actors, 0, self::PER_PAGE);

        return [
            '_template' => 'moderation/accounts.html.twig',
            'rows'      => array_map(fn (Actor $a) => [
                'actor' => $a,
                'state' => Moderation::get($a),
                'notes' => DB::count(Note::class, ['actor_id' => $a->getId()]),
                'ip'    => $a->getIsLocal() ? (Moderation::ipsOf($a->getId())[0] ?? null)?->getIp() : null,
            ], $actors),
            'q'        => $q,
            'origin'   => $origin,
            'status'   => $status,
            'page'     => $page,
            'has_more' => $has_more,
        ];
    }

    public function show(Request $request, int $actor_id): array
    {
        $this->denyAccessUnlessGranted('ROLE_MODERATOR');
        $actor = Actor::getById($actor_id) ?? throw new NotFoundException(_m('No such account.'));
        $state = Moderation::get($actor);

        $choices = [];
        if (!$state?->getDeleted()) {
            $choices[$state?->getSilenced() ? _m('Unsilence') : _m('Silence: only those who follow them see what they write')]                  = $state?->getSilenced() ? 'unsilence' : 'silence';
            $choices[$state?->getSuspended() ? _m('Unsuspend') : _m('Suspend: they can\'t log in, and nothing of theirs is shown or accepted')] = $state?->getSuspended() ? 'unsuspend' : 'suspend';
            $choices[$actor->getIsLocal()
                ? _m('Delete: delete all their notes and tell other servers, then delete the account')
                : _m('Delete: delete what we have of theirs here, and accept nothing more from them')] = 'delete';
        }
        $choices[_m('Only save the note for moderators')] = 'note';

        $form = Form::create([
            ['action', ChoiceType::class, ['label' => _m('Action'), 'choices' => $choices, 'expanded' => true]],
            ['reason', TextareaType::class, ['label' => _m('Reason'), 'required' => false, 'help' => _m('Only moderators see it. For "note", it replaces the note.')]],
            ['confirm_nickname', TextType::class, ['label' => _m('To delete, write their nickname'), 'required' => false, 'attr' => ['autocomplete' => 'off', 'autocapitalize' => 'off', 'spellcheck' => 'false']]],
            ['moderate_account', SubmitType::class, ['label' => _m('Do it'), 'attr' => ['class' => 'danger']]],
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $action = $form->get('action')->getData();
            if ($action === 'delete' && trim($form->get('confirm_nickname')->getData() ?? '') !== $actor->getNickname()) {
                $form->get('confirm_nickname')->addError(new FormError(_m('To delete, write their nickname exactly.')));
            } else {
                try {
                    Moderation::act($action, $actor, Common::actor(), $form->get('reason')->getData());
                    throw new RedirectException('moderation_account', ['actor_id' => $actor->getId()]);
                } catch (ClientException $e) {
                    $form->addError(new FormError($e->getMessage()));
                }
            }
        }

        $ips = $actor->getIsLocal() ? Moderation::ipsOf($actor->getId()) : [];
        return [
            '_template' => 'moderation/account.html.twig',
            'actor'     => $actor,
            'user'      => $actor->getIsLocal() ? LocalUser::getById($actor->getId()) : null,
            'state'     => $state,
            'ips'       => $ips,
            'sharing'   => Moderation::sharingIps($actor->getId(), array_map(fn (ActorIp $ip) => $ip->getIp(), $ips)),
            'counts'    => [
                'notes'     => DB::count(Note::class, ['actor_id' => $actor->getId()]),
                'followers' => DB::count(ActorSubscription::class, ['subscribed_id' => $actor->getId()]),
                'following' => DB::count(ActorSubscription::class, ['subscriber_id' => $actor->getId()]),
            ],
            'notes'      => DB::findBy(Note::class, ['actor_id' => $actor->getId()], order_by: ['id' => 'DESC'], limit: 10),
            'log'        => $log = DB::findBy(ModerationLog::class, ['target_id' => $actor->getId()], order_by: ['id' => 'DESC'], limit: 50),
            'log_actors' => self::actorsOf($log),
            'form'       => $form->createView(),
        ];
    }

    public function log(Request $request): array
    {
        $this->denyAccessUnlessGranted('ROLE_MODERATOR');
        $page    = max($this->int('page') ?? 1, 1);
        $entries = DB::findBy(ModerationLog::class, [], order_by: ['id' => 'DESC'], limit: self::PER_PAGE + 1, offset: self::PER_PAGE * ($page - 1));
        return [
            '_template'  => 'moderation/log.html.twig',
            'entries'    => $entries = \array_slice($entries, 0, self::PER_PAGE),
            'log_actors' => self::actorsOf($entries),
            'page'       => $page,
            'has_more'   => \count($entries) > self::PER_PAGE,
        ];
    }

    /**
     * Those who appear in these entries, by id
     *
     * @param ModerationLog[] $entries
     *
     * @return array<int, Actor>
     */
    private static function actorsOf(array $entries): array
    {
        $actors = [];
        foreach ($entries as $entry) {
            foreach ([$entry->getModeratorId(), $entry->getTargetId()] as $id) {
                if (!\is_null($id)) {
                    $actors[$id] ??= Actor::getById($id);
                }
            }
        }
        return array_filter($actors);
    }
}
