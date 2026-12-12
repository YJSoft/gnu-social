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

namespace Plugin\Poll\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\NoSuchNoteException;
use Plugin\Poll\Entity\Poll;
use Plugin\Poll\Entity\PollResponse;
use Plugin\Poll\Poll as PollPlugin;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Respond to a Poll
 *
 * @package  GNUsocial
 * @category PollPlugin
 *
 * @author    Daniel Brandao <up201705812@fe.up.pt>
 * @copyright 2020 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class AnswerPoll extends Controller
{
    /**
     * Store a vote, and go back to where it was made
     *
     * @throws ClientException
     * @throws NoSuchNoteException
     */
    public function answerPoll(Request $request, string $uuid): RedirectResponse
    {
        $user = Common::ensureLoggedIn();
        $poll = DB::findOneBy(Poll::class, ['uuid' => $uuid], return_null: true);
        // Whoever can't see the note shouldn't know there is a poll
        if (\is_null($poll) || !Note::getById($poll->getNoteId())->isVisibleTo($user)) {
            throw new NoSuchNoteException;
        }

        $form = PollPlugin::voteForm($poll);
        $form->handleRequest($request);
        $selection = $form->isSubmitted() && $form->isValid() ? $form->get('selection')->getData() : null;
        if (\is_null($selection)) {
            throw new ClientException(_m('Please choose one of the options'));
        }
        if (!PollPlugin::canVote($user, $poll)) {
            throw new ClientException(_m('You already voted on this poll'));
        }
        DB::persist(PollResponse::create(['poll_id' => $poll->getId(), 'actor_id' => $user->getId(), 'selection' => $selection]));
        DB::flush();

        return Form::forceRedirect($form, $request);
    }
}
