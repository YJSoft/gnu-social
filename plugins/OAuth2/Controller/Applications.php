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

namespace Plugin\OAuth2\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\RedirectException;
use DateTime;
use Plugin\OAuth2\Entity;
use Plugin\OAuth2\Util\Scopes;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where people manage the applications they make, and those that they gave access to their account
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Applications extends Controller
{
    private const OUT_OF_BAND = 'urn:ietf:wg:oauth:2.0:oob';

    public static function owned(): array
    {
        return [
            '_template'    => 'oauth2/owned.html.twig',
            'applications' => DB::findBy(Entity\Client::class, ['actor_id' => Common::ensureLoggedIn()->getId()], order_by: ['created' => 'DESC']),
        ];
    }

    public static function authorized(): array
    {
        $applications = [];
        foreach (DB::findBy(Entity\AccessToken::class, ['user_id' => Common::ensureLoggedIn()->getId(), 'revoked' => false], order_by: ['created' => 'DESC']) as $token) {
            $client = DB::findOneBy(Entity\Client::class, ['id' => $token->getClientId()], return_null: true);
            if (\is_null($client) || $token->getExpiry() < new DateTime()) {
                continue;
            }
            $applications[$client->getId()] ??= ['client' => $client, 'since' => $token->getCreated(), 'scopes' => []];
            $applications[$client->getId()]['scopes'] += Scopes::describe(Scopes::split($token->getTokenScopes()));
        }
        return ['_template' => 'oauth2/authorized.html.twig', 'applications' => $applications];
    }

    /**
     * Remove the access that someone gave to an application
     */
    public function revoke(Request $request, string $id): array
    {
        $user   = Common::ensureLoggedIn();
        $client = DB::findOneBy(Entity\Client::class, ['id' => $id], return_null: true);
        if (\is_null($client) || DB::count(Entity\AccessToken::class, ['client_id' => $id, 'user_id' => $user->getId(), 'revoked' => false]) === 0) {
            throw new ClientException(_m('No such application.'), 404);
        }
        $form = Form::create([
            ['revoke_application', SubmitType::class, ['label' => _m('Remove access'), 'attr' => ['class' => 'danger']]],
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $client->revokeTokens($user->getId());
            DB::flush();
            throw self::backToSettings('settings-oauth2-authorized-details');
        }
        return ['_template' => 'oauth2/revoke.html.twig', 'client' => $client, 'form' => $form->createView()];
    }

    private static function backToSettings(string $section): RedirectException
    {
        return new RedirectException('person_actor_settings', ['actor_id' => Common::ensureLoggedIn()->getActor()->getPublicId(), 'open' => $section, '_fragment' => $section]);
    }

    private static function form(?Entity\Client $client): FormInterface
    {
        $scopes   = \is_null($client) ? ['read'] : Scopes::split($client->getScopes());
        $detailed = array_values(array_filter(Scopes::all(), fn (string $scope) => str_contains($scope, ':')));
        $main     = array_flip(array_map(fn (string $description) => _m($description), Scopes::main()));
        return Form::create([
            ['client_name', TextType::class, ['label' => _m('Application name'), 'attr' => ['maxlength' => 191], 'data' => $client?->getName()]],
            ['website', TextType::class, ['label' => _m('Application website'), 'required' => false, 'data' => $client?->getWebsite(), 'attr' => ['placeholder' => 'https://']]],
            ['redirect_uris', TextareaType::class, [
                'label' => _m('Redirect URIs'),
                'help'  => _m('One per line. Use {oob} to show the code instead, for local tests', ['{oob}' => self::OUT_OF_BAND]),
                'data'  => \is_null($client) ? self::OUT_OF_BAND : implode("\n", $client->getRedirectUri()),
            ]],
            ['scopes', ChoiceType::class, ['label' => _m('What it can do'), 'multiple' => true, 'expanded' => true, 'required' => false, 'choices' => $main, 'data' => array_values(array_intersect($scopes, $main))]],
            ['detailed_scopes', ChoiceType::class, [
                'label'    => _m('Or only some parts of it'), 'multiple' => true, 'expanded' => true, 'required' => false,
                'choices'  => array_combine($detailed, $detailed),
                'data'     => array_values(array_intersect($scopes, $detailed)),
            ]],
            ['save_application', SubmitType::class, ['label' => \is_null($client) ? _m('Create') : _m('Save changes')]],
        ]);
    }

    /**
     * @return null|array<string, mixed> what was sent, if it was and it's fine
     */
    private static function handleForm(FormInterface $form, Request $request): ?array
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return null;
        }
        $args = $form->getData();
        $data = Entity\Client::validate($args['client_name'], $args['redirect_uris'], [...$args['scopes'], ...$args['detailed_scopes']], $args['website'], $invalid);
        if (\is_null($data)) {
            $form->get($invalid)->addError(new FormError(match ($invalid) {
                'redirect_uris' => _m('These need to be one or more addresses, such as https://example.com/callback'),
                'scopes'        => _m('Choose at least one'),
                'website'       => _m('This needs to be an address, such as https://example.com'),
                default         => _m('This is too long, or empty'),
            }));
        }
        return $data;
    }

    public function create(Request $request): array
    {
        $user = Common::ensureLoggedIn();
        $form = self::form(null);
        if (!\is_null($data = self::handleForm($form, $request))) {
            $client = Entity\Client::register($data, $user->getId());
            $client->createOwnToken();
            DB::flush();
            throw new RedirectException('oauth2_application_edit', ['id' => $client->getId()]);
        }
        return ['_template' => 'oauth2/application.html.twig', 'client' => null, 'form' => $form->createView(), '_status' => $form->isSubmitted() ? 422 : null];
    }

    public function edit(Request $request, string $id): array
    {
        $user   = Common::ensureLoggedIn();
        $client = DB::findOneBy(Entity\Client::class, ['id' => $id, 'actor_id' => $user->getId()], return_null: true);
        if (\is_null($client)) {
            throw new ClientException(_m('No such application.'), 404);
        }

        $form = self::form($client);
        if (!\is_null($data = self::handleForm($form, $request))) {
            foreach ($data as $property => $value) {
                $client->{'set' . str_replace('_', '', ucwords($property, '_'))}($value);
            }
            DB::persist($client);
            DB::flush();
            throw new RedirectException('oauth2_application_edit', ['id' => $id]);
        }

        $regenerate = Form::create([['regenerate_token', SubmitType::class, ['label' => _m('Regenerate access token')]]]);
        $regenerate->handleRequest($request);
        if ($regenerate->isSubmitted() && $regenerate->isValid()) {
            $client->revokeTokens($user->getId());
            $client->createOwnToken();
            DB::flush();
            throw new RedirectException('oauth2_application_edit', ['id' => $id]);
        }

        $delete = Form::create([['delete_application', SubmitType::class, ['label' => _m('Delete application'), 'attr' => ['class' => 'danger']]]]);
        $delete->handleRequest($request);
        if ($delete->isSubmitted() && $delete->isValid()) {
            $client->revokeTokens();
            DB::remove($client);
            DB::flush();
            throw self::backToSettings('settings-oauth2-applications-details');
        }

        return [
            '_template'  => 'oauth2/application.html.twig',
            'client'     => $client,
            'token'      => $client->ownToken(),
            'form'       => $form->createView(),
            'regenerate' => $regenerate->createView(),
            'delete'     => $delete->createView(),
            '_status'    => $form->isSubmitted() ? 422 : null,
            '_headers'   => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'],
        ];
    }
}
