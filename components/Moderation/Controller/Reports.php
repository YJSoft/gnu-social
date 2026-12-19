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
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\NotFoundException;
use App\Util\Exception\RedirectException;
use Component\Moderation\Entity\Report;
use Component\Moderation\Moderation;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Reporting an account or a note, and where moderators go through what was reported, as in Mastodon
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Reports extends Controller
{
    private const PER_PAGE = 50;

    public function reportNote(Request $request, int $note_id): array
    {
        $note = Note::getById($note_id);
        if (\is_null($note) || !$note->isVisibleTo(Common::actor())) {
            throw new NotFoundException(_m('No such note.'));
        }
        return $this->reportForm($request, $note->getActor(), $note);
    }

    public function reportActor(Request $request, int $actor_id): array
    {
        return $this->reportForm($request, Actor::getById($actor_id) ?? throw new NotFoundException(_m('No such account.')), null);
    }

    private function reportForm(Request $request, Actor $target, ?Note $note): array
    {
        $reporter = Common::ensureLoggedIn()->getActor();
        if ($reporter->getId() === $target->getId()) {
            throw new ClientException(_m('You can\'t report yourself.'));
        }
        $host   = $target->getIsLocal() ? null : parse_url($target->getUri(), \PHP_URL_HOST);
        $fields = [
            ['comment', TextareaType::class, [
                'label'       => _m('What is wrong'),
                'required'    => false,
                'help'        => _m('Only the moderators see it.'),
                'constraints' => [new Length(max: 1000)],
            ]],
        ];
        if (!\is_null($host)) {
            $fields[] = ['forward', CheckboxType::class, [
                'label'    => _m('Also send it to {host}, without saying who you are', ['host' => $host]),
                'required' => false,
                'data'     => true,
            ]];
        }
        $fields[] = ['send_report', SubmitType::class, ['label' => _m('Report'), 'attr' => ['class' => 'danger']]];
        $form     = Form::create($fields);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            Moderation::report(
                $reporter,
                $target,
                \is_null($note) ? [] : [$note],
                $form->get('comment')->getData(),
                forward: !\is_null($host) && $form->get('forward')->getData(),
            );
            return [
                '_template' => 'moderation/report_sent.html.twig',
                'target'    => $target,
            ];
        }
        return [
            '_template' => 'moderation/report_form.html.twig',
            'target'    => $target,
            'note'      => $note,
            'form'      => $form->createView(),
        ];
    }

    public function list(Request $request): array
    {
        $this->denyAccessUnlessGranted('ROLE_MODERATOR');
        $status  = $this->string('status') === 'resolved' ? 'resolved' : 'open';
        $page    = max($this->int('page') ?? 1, 1);
        $reports = DB::findBy(Report::class, ['status' => $status], order_by: ['id' => 'DESC'], limit: self::PER_PAGE + 1, offset: self::PER_PAGE * ($page - 1));
        return [
            '_template' => 'moderation/reports.html.twig',
            'reports'   => \array_slice($reports, 0, self::PER_PAGE),
            'status'    => $status,
            'page'      => $page,
            'has_more'  => \count($reports) > self::PER_PAGE,
            'open'      => Moderation::openReports(),
        ];
    }

    public function show(Request $request, int $report_id): array
    {
        $this->denyAccessUnlessGranted('ROLE_MODERATOR');
        $report = DB::findOneBy(Report::class, ['id' => $report_id], return_null: true) ?? throw new NotFoundException(_m('No such report.'));
        $target = $report->getTarget();
        $state  = Moderation::get($target);

        $choices = [$report->isOpen() ? _m('Resolve, doing nothing else') : _m('Reopen') => $report->isOpen() ? 'resolve' : 'reopen'];
        if ($report->isOpen() && !$state?->getDeleted()) {
            if (!$state?->getSilenced()) {
                $choices[_m('Silence the account and resolve')] = 'silence';
            }
            if (!$state?->getSuspended()) {
                $choices[_m('Suspend the account and resolve')] = 'suspend';
            }
        }
        $fields = [
            ['action', ChoiceType::class, ['label' => _m('Action'), 'choices' => $choices, 'expanded' => true, 'data' => array_values($choices)[0]]],
            ['resolution', TextareaType::class, ['label' => _m('Note for moderators'), 'required' => false, 'help' => _m('Also saved in the moderation log, if the account is acted on.')]],
            ['handle_report', SubmitType::class, ['label' => _m('Do it')]],
        ];
        $form = Form::create($fields);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $action     = $form->get('action')->getData();
            $resolution = $form->get('resolution')->getData();
            try {
                if (\in_array($action, ['silence', 'suspend'], true)) {
                    Moderation::act($action, $target, Common::actor(), trim(_m('Report #{id}', ['id' => $report->getId()]) . ': ' . ($resolution ?? $report->getComment() ?? '')));
                }
                Moderation::resolve($report, Common::actor(), $resolution, resolved: $action !== 'reopen');
                throw new RedirectException('moderation_report', ['report_id' => $report->getId()]);
            } catch (ClientException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        $forward = null;
        if ($report->getIsLocal() && !$report->getForwarded() && !\is_null($target) && !$target->getIsLocal()) {
            $forward = Form::create([['forward_report', SubmitType::class, ['label' => _m('Send it to {host}', ['host' => parse_url($target->getUri(), \PHP_URL_HOST)])]]]);
            $forward->handleRequest($request);
            if ($forward->isSubmitted() && $forward->isValid()) {
                Moderation::forward($report);
                throw new RedirectException('moderation_report', ['report_id' => $report->getId()]);
            }
        }

        return [
            '_template' => 'moderation/report.html.twig',
            'report'    => $report,
            'reporter'  => $report->getReporter(),
            'target'    => $target,
            'state'     => $state,
            'notes'     => $report->getNotes(),
            'missing'   => \count($report->getNoteIdList()) - \count($report->getNotes()),
            'resolver'  => \is_null($report->getResolvedBy()) ? null : Actor::getById($report->getResolvedBy()),
            'others'    => DB::count(Report::class, ['target_id' => $report->getTargetId()]) - 1,
            'form'      => $form->createView(),
            'forward'   => $forward?->createView(),
        ];
    }
}
