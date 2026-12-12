<?php

declare(strict_types = 1);

namespace Component\Circle\Controller;

use App\Core\Controller;
use App\Core\DB;
use function App\Core\I18n\_m;
use App\Entity as E;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\RedirectException;
use Component\Circle\Form\SelfTagsForm;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\HttpFoundation\Request;

class SelfTagsSettings extends Controller
{
    /**
     * Generic settings page for an Actor's self tags
     */
    public static function settingsSelfTags(Request $request, E\Actor $target, string $details_id)
    {
        $actor = Common::actor();
        if (!$actor->canModerate($target)) {
            throw new ClientException(_m('You don\'t have enough permissions to edit {nickname}\'s settings', ['{nickname}' => $target->getNickname()]));
        }

        $actor_self_tags            = $target->getSelfTags();
        [$add_form, $existing_form] = SelfTagsForm::handleTags(
            $request,
            $actor_self_tags,
            handle_new: /**
             * Handle adding tags
             *
             * @param mixed $form
             */
            function ($form) use ($request, $target, $details_id) {
                $data = $form->getData();
                $target->addSelfTags($data['new-tags']);
                DB::flush();
                throw new RedirectException($request->attributes->get('_route'), ['actor_id' => $target->getId(), 'open' => $details_id, '_fragment' => $details_id]);
            },
            handle_existing: /**
             * Handle changes to the existing tags
             *
             * @param mixed $form
             */
            function ($form, array $form_definition) use ($request, $target, $details_id) {
                $removed = [];
                foreach (array_chunk($form_definition, 2) as $entry) {
                    /** @var SubmitButton $remove */
                    $remove = $form->get($entry[1][0]);
                    if ($remove->isClicked()) {
                        $removed[] = $entry[0][2]['data'];
                    }
                }
                if ($removed !== []) {
                    $target->removeSelfTags($removed);
                    DB::flush();
                    throw new RedirectException($request->attributes->get('_route'), ['actor_id' => $target->getId(), 'open' => $details_id, '_fragment' => $details_id]);
                }
            },
            remove_label: _m('Remove self tag'),
            add_label: _m('Add self tag'),
        );

        return [
            '_template'               => 'self_tags_settings.fragment.html.twig',
            'add_self_tags_form'      => $add_form->createView(),
            'existing_self_tags_form' => $existing_form?->createView(),
        ];
    }
}
