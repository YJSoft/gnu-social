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

namespace Plugin\Poll;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Core\Modules\Plugin;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Formatting;
use EventResult;
use Plugin\Poll\Entity\PollResponse;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Poll plugin main class. A poll belongs to a note, whose text is the question
 *
 * @package  GNUsocial
 * @category Poll
 *
 * @author    Daniel Brandao <up201705812@fe.up.pt>
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2020-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Poll extends Plugin
{
    public static function cacheKey(int $note_id): string
    {
        return "note-poll-{$note_id}";
    }

    /**
     * Map URLs to actions
     */
    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('newpoll', '/main/poll/new/{num<\d+>?5}', [Controller\NewPoll::class, 'newPoll']);
        $r->connect('poll_vote', '/main/poll/{uuid<' . Router::UUID_REGEX . '>}/vote', [Controller\AnswerPoll::class, 'answerPoll'], options: ['methods' => ['POST']]);
        return Event::next;
    }

    /**
     * Link to the page to create a poll, where notes are written
     */
    public function onAppendComposerOptions(Request $request, array &$res): EventResult
    {
        $res[] = Formatting::twigRenderFile('poll/composer_link.html.twig', []);
        return Event::next;
    }

    /**
     * The form to vote on $poll
     */
    public static function voteForm(Entity\Poll $poll): FormInterface
    {
        $choices = [];
        foreach ($poll->getOptionsArr() as $i => $option) {
            $choices[$option] = $i + 1;
        }
        return Form::create([
            ['selection', ChoiceType::class, ['label' => $poll->getQuestion(), 'label_attr' => ['class' => 'visually-hidden'], 'choices' => $choices, 'expanded' => true]],
            // Is the name of the form too, and there may be more than one in the page
            ["poll_vote_{$poll->getUuid()}", SubmitType::class, ['label' => _m('Vote')]],
        ], form_options: ['action' => Router::url('poll_vote', ['uuid' => $poll->getUuid()], Router::ABSOLUTE_PATH)]);
    }

    public static function canVote(null|LocalUser|Actor $actor, Entity\Poll $poll): bool
    {
        return !\is_null($actor) && !PollResponse::exists($poll->getId(), $actor->getId());
    }

    /**
     * Show the poll of $note, if it has one. Either the form to vote, or the results for whom already did, or can't
     */
    public function onShowNoteContent(Request $request, Note $note, array &$res): EventResult
    {
        $poll = Cache::get(
            self::cacheKey($note->getId()),
            fn () => DB::findOneBy(Entity\Poll::class, ['note_id' => $note->getId()], return_null: true),
        );
        if (!$poll instanceof Entity\Poll) {
            return Event::next;
        }
        $res[] = Formatting::twigRenderFile('poll/view.html.twig', [
            'poll' => $poll,
            'form' => self::canVote(Common::user(), $poll) ? self::voteForm($poll)->createView() : null,
        ]);
        return Event::next;
    }

    /**
     * Delete the poll, and its votes, along with its note
     */
    public function onNoteDeleteRelated(Note &$note, Actor $actor): EventResult
    {
        foreach (DB::findBy(Entity\Poll::class, ['note_id' => $note->getId()]) as $poll) {
            foreach (DB::findBy(PollResponse::class, ['poll_id' => $poll->getId()]) as $response) {
                DB::remove($response);
            }
            DB::remove($poll);
        }
        Cache::delete(self::cacheKey($note->getId()));
        return Event::next;
    }
}
