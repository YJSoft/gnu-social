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

namespace Plugin\Cover\Controller;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Form;
use App\Core\GSFile;
use function App\Core\I18n\_m;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\RedirectException;
use Plugin\Cover\Entity\Cover as CoverEntity;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\File as F;

/**
 * Cover controller
 *
 * @package  GNUsocial
 * @category CoverPlugin
 *
 * @author    Daniel Brandao <up201705812@fe.up.pt>
 * @copyright 2020 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Cover
{
    /**
     * Display and handle the cover edit page, where a user can add or
     * edit their cover image
     *
     * @return ControllerResultType
     */
    public static function coverSettings(Request $request): array
    {
        $user     = Common::user();
        $actor_id = $user->getId();

        $form = Form::create([
            ['cover', FileType::class, ['label' => _m('Cover'), 'help' => _m('You can upload your personal cover. The maximum file size is 2MB.'), 'required' => false,
                'constraints'                   => [
                    new F([
                        'maxSize'   => '2048k',
                        'mimeTypes' => [
                            'image/gif',
                            'image/png',
                            'image/jpeg',
                            'image/bmp',
                            'image/webp',
                        ],
                        'mimeTypesMessage' => _m('Please upload a valid image'),
                    ]), ], ]],
            ['save_cover', SubmitType::class, ['label' => _m('Submit')]],
        ]);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (\is_null($file = $form->getData()['cover'])) {
                $form->addError(new FormError(_m('Please upload a valid image')));
            } else {
                $attachment = GSFile::storeFileAsAttachment($file);
                DB::persist($attachment);
                DB::flush();
                DB::findOneBy(CoverEntity::class, ['actor_id' => $actor_id], return_null: true)?->delete();
                DB::persist(CoverEntity::create(['actor_id' => $actor_id, 'attachment_id' => $attachment->getId()]));
                DB::flush();
                Cache::delete(CoverEntity::cacheKey($actor_id));
                throw new RedirectException();
            }
        }

        $removeForm = null;
        $cover      = DB::findOneBy(CoverEntity::class, ['actor_id' => $actor_id], return_null: true);
        if (!\is_null($cover)) {
            $form2 = Form::create([
                ['remove_cover', SubmitType::class, ['label' => _m('Remove')]],
            ]);
            $form2->handleRequest($request);
            if ($form2->isSubmitted() && $form2->isValid()) {
                $cover->delete();
                throw new RedirectException();
            }
            $removeForm = $form2->createView();
        }
        return ['_template' => 'cover/cover.html.twig', 'cover' => $form->createView(), 'cover_remove_form' => $removeForm];
    }

    /**
     * The cover image of a local user
     *
     * @throws ClientException
     */
    public function cover(string $nickname): Response
    {
        $user       = LocalUser::getByNickname($nickname);
        $attachment = \is_null($user) ? null : CoverEntity::getByActorId($user->getId())?->getAttachment();
        if (\is_null($path = $attachment?->getPath()) || !file_exists($path)) {
            throw new ClientException(_m('No such cover.'), 404);
        }
        return GSFile::sendFile($path, $attachment->getMimetype(), _m('Cover'));
    }
}
