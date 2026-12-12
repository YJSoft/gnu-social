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

use App\Core\Cache;
use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Core\VisibilityScope;
use App\Util\Common;
use App\Util\Exception\RedirectException;
use Component\Posting\Posting;
use Plugin\Poll\Entity\Poll;
use Plugin\Poll\Poll as PollPlugin;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Create a Poll
 *
 * @package  GNUsocial
 * @category PollPlugin
 *
 * @author    Daniel Brandao <up201705812@fe.up.pt>
 * @copyright 2020 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class NewPoll extends Controller
{
    private const MAX_OPTS = 10;
    private const MIN_OPTS = 2;

    /**
     * Create a poll, and the note it belongs to
     *
     * @param int $num how many fields for options to show. Only the first two need to be filled in
     *
     * @throws RedirectException
     */
    public function newPoll(Request $request, int $num): array
    {
        $actor = Common::ensureLoggedIn()->getActor();
        $num   = Common::clamp($num, self::MIN_OPTS, self::MAX_OPTS);

        $visibility = [_m('Public') => VisibilityScope::EVERYWHERE->value, _m('Local') => VisibilityScope::LOCAL->value];
        if (Common::config('site', 'private')) {
            unset($visibility[_m('Public')]);
        }

        $fields = [['question', TextType::class, ['label' => _m('Question'), 'constraints' => [
            new NotBlank(message: _m('Please enter a question')),
            new Length(['max' => Common::config('site', 'text_limit')]),
        ]]]];
        for ($i = 1; $i <= $num; ++$i) {
            $fields[] = ["option_{$i}", TextType::class, [
                'label'       => _m('Option {number}', ['number' => $i]),
                'required'    => $i <= self::MIN_OPTS,
                'constraints' => [new Length(['max' => 200])],
            ]];
        }
        $fields[] = ['visibility', ChoiceType::class, ['label' => _m('Visibility:'), 'choices' => $visibility]];
        $fields[] = ['post_poll', SubmitType::class, ['label' => _m('Post')]];
        $form     = Form::create($fields);

        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            $data    = $form->getData();
            $options = [];
            for ($i = 1; $i <= $num; ++$i) {
                // They're stored one per line
                $options[] = trim(preg_replace('/\s+/u', ' ', $data["option_{$i}"] ?? ''));
            }
            $options = array_values(array_unique(array_filter($options, fn ($o) => $o !== '')));
            if (\count($options) < self::MIN_OPTS) {
                $form->addError(new FormError(_m('A poll needs at least two different options')));
            }
            if ($form->isValid()) {
                [, $note] = Posting::storeLocalNote(
                    actor: $actor,
                    content: $data['question'],
                    content_type: 'text/plain',
                    locale: Common::currentLanguage()->getLocale(),
                    scope: VisibilityScope::from($data['visibility']),
                );
                DB::persist(Poll::create([
                    'actor_id' => $actor->getId(),
                    'question' => $data['question'],
                    'options'  => implode("\n", $options),
                    'note_id'  => $note->getId(),
                ]));
                DB::flush();
                // It may have been shown already, since the note is stored first
                Cache::delete(PollPlugin::cacheKey($note->getId()));
                throw new RedirectException('note_view', ['note_id' => $note->getUuid()]);
            }
        }

        return ['_template' => 'poll/newpoll.html.twig', 'form' => $form->createView()];
    }
}
