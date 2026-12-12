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

namespace Plugin\ActivityPub\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Core\Router;
use App\Util\Common;
use App\Util\Exception\RedirectException;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubRelay;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where the operators add and remove relays
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Relays extends Controller
{
    public function manage(Request $request): array
    {
        $this->denyAccessUnlessGranted('ROLE_OPERATOR');

        $add = Form::create([
            ['inbox_url', UrlType::class, [
                'label'            => _m('Relay URL'),
                'help'             => _m('The address of its inbox, which usually ends with /inbox'),
                'default_protocol' => null,
                'attr'             => ['placeholder' => 'https://relay.example.com/inbox'],
            ]],
            ['add_relay', SubmitType::class, ['label' => _m('Add and enable')]],
        ]);
        $add->handleRequest($request);
        if ($add->isSubmitted()) {
            $url = trim($add->get('inbox_url')->getData() ?? '');
            if (!Common::isValidHttpUrl($url) || ActivityPub::sameAuthority($url, Router::url('root', type: Router::ABSOLUTE_URL))) {
                $add->get('inbox_url')->addError(new FormError(_m('This is not the address of a relay')));
            } elseif (DB::count(ActivitypubRelay::class, ['inbox_url' => $url]) > 0) {
                $add->get('inbox_url')->addError(new FormError(_m('This relay was already added')));
            }
            if ($add->isValid()) {
                $relay = ActivitypubRelay::create(['inbox_url' => $url]);
                $relay->enable();
                DB::persist($relay);
                DB::flush();
                throw new RedirectException('activitypub_relays');
            }
        }

        $relays = [];
        foreach (DB::findBy(ActivitypubRelay::class, [], order_by: ['id' => 'ASC']) as $relay) {
            $id     = $relay->getId();
            $in_use = \in_array($relay->getState(), [ActivitypubRelay::PENDING, ActivitypubRelay::ACCEPTED]);
            $form   = Form::create([
                ["toggle_relay_{$id}", SubmitType::class, ['label' => $in_use ? _m('Disable') : _m('Enable')]],
                ["remove_relay_{$id}", SubmitType::class, ['label' => _m('Remove'), 'attr' => ['class' => 'danger']]],
            ]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var \Symfony\Component\Form\SubmitButton $button */
                $button = $form->get("remove_relay_{$id}");
                $remove = $button->isClicked();
                if ($in_use) {
                    $relay->disable();
                } elseif (!$remove) {
                    $relay->enable();
                }
                if ($remove) {
                    DB::remove($relay);
                } else {
                    DB::persist($relay);
                }
                DB::flush();
                throw new RedirectException('activitypub_relays');
            }
            $relays[] = ['relay' => $relay, 'form' => $form->createView()];
        }

        return [
            '_template' => 'activitypub/relays.html.twig',
            'add_form'  => $add->createView(),
            'relays'    => $relays,
        ];
    }
}
