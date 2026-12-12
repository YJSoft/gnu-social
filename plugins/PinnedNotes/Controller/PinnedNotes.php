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

namespace Plugin\PinnedNotes\Controller;

use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\NoSuchNoteException;
use Component\Collection\Util\Controller\FeedController;
use Plugin\PinnedNotes\Entity as E;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;

/**
 * @extends FeedController<Note>
 */
class PinnedNotes extends FeedController
{
    public function listPinsByNickname(Request $request, string $nickname)
    {
        $actor = LocalUser::getByNickname($request->attributes->get('nickname'))->getActor();
        return $this->listPins($request, $actor->getId());
    }

    public function listPinsById(Request $request, int $actor_id)
    {
        return $this->listPins($request, $actor_id);
    }

    public function listPins(Request $request, int $id)
    {
        return [
            '_template'  => 'collection/notes.html.twig',
            'page_title' => _m('Pinned notes'),
            'notes'      => $this->query('pinned:true actor:' . $id)['notes'],
        ];
    }

    public function togglePin(Request $request, int $note_id)
    {
        $user = Common::ensureLoggedIn();
        $note = DB::findOneBy('note', ['id' => $note_id]);
        if ($user->getId() !== $note?->getActorId()) {
            throw new NoSuchNoteException();
        }

        $opts      = ['note_id' => $note_id, 'actor_id' => $user->getId()];
        $is_pinned = !\is_null(DB::findOneBy(E\PinnedNotes::class, $opts, return_null: true));

        $form = Form::create([
            ['toggle_pin', SubmitType::class, [
                'label' => $is_pinned ? _m('Unpin this note') : _m('Pin this note'),
                'attr'  => [
                    'title' => $is_pinned ? _m('Unpin this note') : _m('Pin this note'),
                ],
            ]],
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            $opts = ['note_id' => $note_id, 'actor_id' => $user->getId()];
            if ($is_pinned) {
                $pinned = DB::findOneBy(E\PinnedNotes::class, $opts);
                DB::remove($pinned);
            } else {
                DB::persist(E\PinnedNotes::create($opts));
            }
            DB::flush();

            $this->redirectBack($note_id);
        }

        return [
            '_template'   => 'PinnedNotes/toggle.html.twig',
            'note'        => $note,
            'title'       => _m($is_pinned ? 'Unpin note' : 'Pin note'),
            'toggle_form' => $form->createView(),
        ];
    }
}
