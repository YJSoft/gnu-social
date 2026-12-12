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

namespace Plugin\Favourite\Controller;

use App\Core\DB;
use App\Core\Event;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\InvalidFormException;
use App\Util\Exception\NoLoggedInUser;
use App\Util\Exception\NoSuchNoteException;
use App\Util\Exception\RedirectException;
use App\Util\Exception\ServerException;
use Component\Collection\Util\Controller\FeedController;
use Component\Notification\Entity\Attention;
use Plugin\Favourite\Entity\NoteFavourite;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;

/**
 * @extends FeedController<Note>
 */
class Favourite extends FeedController
{
    /**
     * @throws InvalidFormException
     * @throws NoLoggedInUser
     * @throws NoSuchNoteException
     * @throws RedirectException
     * @throws ServerException
     */
    public function favouriteAddNote(Request $request, int $note_id): bool|array
    {
        $user               = Common::ensureLoggedIn();
        $actor_id           = $user->getId();
        $opts               = ['id' => $note_id];
        $add_favourite_note = DB::findOneBy(Note::class, $opts);
        if (\is_null($add_favourite_note)) {
            throw new NoSuchNoteException();
        }

        $form_add_to_favourite = Form::create([
            ['add_favourite', SubmitType::class,
                [
                    'label' => _m('Favourite note!'),
                    'attr'  => [
                        'title' => _m('Favourite this note!'),
                    ],
                ],
            ],
        ]);

        $form_add_to_favourite->handleRequest($request);

        if ($form_add_to_favourite->isSubmitted()) {
            if (!\is_null($activity = \Plugin\Favourite\Favourite::favourNote(note_id: $note_id, actor_id: $actor_id))) {
                $actor = Actor::getById($actor_id);
                foreach ($actor->getSubscribers() as $subscriber) {
                    $target_id = $subscriber->getId();
                    DB::persist(Attention::create(['object_type' => Activity::schemaName(), 'object_id' => $activity->getId(), 'target_id' => $target_id]));
                    $effective_attentions[$target_id] = $subscriber;
                }
                DB::flush();
                Event::handle('NewNotification', [$actor, $activity, $activity->getAttentionTargets(), _m('{actor_id} favoured note {note_id}.', ['{actor_id}' => $actor->getId(), '{note_id}' => $activity->getObjectId()])]);
            } else {
                throw new ClientException(_m('Note already favoured!'));
            }

            $this->redirectBack($note_id);
        }

        return [
            '_template'     => 'favourite/add_to_favourites.html.twig',
            'note'          => $add_favourite_note,
            'add_favourite' => $form_add_to_favourite->createView(),
        ];
    }

    /**
     * @throws InvalidFormException
     * @throws NoLoggedInUser
     * @throws NoSuchNoteException
     * @throws RedirectException
     * @throws ServerException
     */
    public function favouriteRemoveNote(Request $request, int $note_id): array
    {
        $user                  = Common::ensureLoggedIn();
        $actor_id              = $user->getId();
        $opts                  = ['id' => $note_id];
        $remove_favourite_note = DB::findOneBy(Note::class, $opts);
        if (\is_null($remove_favourite_note)) {
            throw new NoSuchNoteException();
        }

        $form_remove_favourite = Form::create([
            ['remove_favourite', SubmitType::class,
                [
                    'label' => _m('Remove favourite'),
                    'attr'  => [
                        'title' => _m('Remove note from favourites.'),
                    ],
                ],
            ],
        ]);

        $form_remove_favourite->handleRequest($request);
        if ($form_remove_favourite->isSubmitted()) {
            if (!\is_null($activity = \Plugin\Favourite\Favourite::unfavourNote(note_id: $note_id, actor_id: $actor_id))) {
                $actor = Actor::getById($actor_id);
                foreach ($actor->getSubscribers() as $subscriber) {
                    $target_id = $subscriber->getId();
                    DB::persist(Attention::create(['object_type' => Activity::schemaName(), 'object_id' => $activity->getId(), 'target_id' => $target_id]));
                    $effective_attentions[$target_id] = $subscriber;
                }
                DB::flush();
                Event::handle('NewNotification', [$actor, $activity, $activity->getAttentionTargets(), _m('{actor_id} unfavoured note {note_id}.', ['{actor_id}' => $actor->getId(), '{note_id}' => $activity->getObjectId()])]);
            } else {
                throw new ClientException(_m('Note already unfavoured!'));
            }

            $this->redirectBack($note_id);
        }

        $note = DB::findOneBy(Note::class, ['id' => $note_id]);
        return [
            '_template'        => 'favourite/remove_from_favourites.html.twig',
            'note'             => $note,
            'remove_favourite' => $form_remove_favourite->createView(),
        ];
    }

    public function favouritesViewByActorId(Request $request, int $actor_id)
    {
        $notes = $this->queryNotes(
            'favourite.actor_id = :id',
            ['id' => $actor_id],
            join: [NoteFavourite::class, 'favourite', 'favourite.note_id = note.id'],
            order_by: ['favourite.created' => 'DESC', 'note.id' => 'DESC'],
        );

        return [
            '_template'  => 'collection/notes.html.twig',
            'page_title' => _m('Favourites'),
            'notes'      => $notes,
        ];
    }

    public function favouritesViewByActorNickname(Request $request, string $nickname)
    {
        $user = DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
        return $this->favouritesViewByActorId($request, $user->getId());
    }

    /**
     *  Reverse favourites stream
     *
     * @throws NoLoggedInUser user not logged in
     *
     * @return array template
     */
    public function reverseFavouritesViewByActorId(Request $request, int $actor_id): array
    {
        $notes = $this->queryNotes(
            'note.actor_id = :id AND note.id IN (SELECT favourite.note_id FROM ' . NoteFavourite::class . ' favourite WHERE favourite.actor_id != :id)',
            ['id' => $actor_id],
        );

        return [
            '_template'  => 'collection/notes.html.twig',
            'page_title' => _m('Reverse favourites'),
            'notes'      => $notes,
        ];
    }

    public function reverseFavouritesViewByActorNickname(Request $request, string $nickname)
    {
        $user = DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
        return $this->reverseFavouritesViewByActorId($request, $user->getId());
    }
}
