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

namespace Plugin\CustomEmoji\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Util\Common;
use App\Util\Exception\RedirectException;
use Plugin\CustomEmoji\Entity\CustomEmoji;
use RuntimeException;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Where the operators add and remove our emojis
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Manage extends Controller
{
    public function manage(Request $request): array
    {
        $this->denyAccessUnlessGranted('ROLE_OPERATOR');

        $emojis = [];
        foreach (CustomEmoji::getLocal() as $emoji) {
            $emojis[$emoji->getShortcode()] = $emoji;
        }

        $add = Form::create([
            ['images', FileType::class, [
                'label'    => _m('Images'),
                'multiple' => true,
                'help'     => _m('PNG, GIF, WebP, AVIF, JPEG or SVG, of up to {size} KB each', ['{size}' => intdiv((int) Common::config('customemoji', 'max_size'), 1024)]),
                'attr'     => ['accept' => implode(',', CustomEmoji::MIMETYPES)],
            ]],
            ['shortcode', TextType::class, [
                'label'    => _m('Name'),
                'required' => false,
                'help'     => _m('Letters, numbers and underscores. By default, the name of the file. If there is one with the same name, it is replaced'),
                'attr'     => ['placeholder' => 'blobcat', 'autocapitalize' => 'off', 'spellcheck' => 'false'],
            ]],
            ['category', TextType::class, ['label' => _m('Category'), 'required' => false, 'constraints' => [new Length(max: 64)]]],
            ['add_emojis', SubmitType::class, ['label' => _m('Add')]],
        ]);
        $add->handleRequest($request);
        if ($add->isSubmitted() && $add->isValid() && $this->add($add)) {
            throw new RedirectException('custom_emoji_manage');
        }

        $remove = null;
        if ($emojis !== []) {
            $shortcodes = array_map('strval', array_keys($emojis));
            $remove     = Form::create([
                ['selected', ChoiceType::class, ['label' => _m('Emojis'), 'choices' => array_combine($shortcodes, $shortcodes), 'multiple' => true, 'expanded' => true, 'required' => false]],
                ['remove_emojis', SubmitType::class, ['label' => _m('Remove the selected ones'), 'attr' => ['class' => 'danger']]],
            ]);
            $remove->handleRequest($request);
            if ($remove->isSubmitted() && $remove->isValid()) {
                foreach ($remove->get('selected')->getData() as $shortcode) {
                    $emojis[$shortcode]->delete();
                }
                throw new RedirectException('custom_emoji_manage');
            }
        }

        return [
            '_template'   => 'custom_emoji/manage.html.twig',
            'add_form'    => $add->createView(),
            'remove_form' => $remove?->createView(),
            'emojis'      => $emojis,
        ];
    }

    /**
     * Add those that are valid, and say what's wrong with the rest
     */
    private function add(FormInterface $form): bool
    {
        /** @var UploadedFile[] $files */
        $files    = $form->get('images')->getData();
        $name     = trim($form->get('shortcode')->getData() ?? '', ": \t");
        $category = trim($form->get('category')->getData() ?? '') ?: null;
        if ($name !== '' && \count($files) > 1) {
            $form->get('shortcode')->addError(new FormError(_m('With more than one image, their names are those of the files')));
            return false;
        }
        foreach ($files as $file) {
            $shortcode = $name !== '' ? $name : pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME);
            if (preg_match('/^[A-Za-z0-9_]{2,64}$/D', $shortcode) !== 1) {
                $form->get('shortcode')->addError(new FormError(_m('{name} can\'t be used as a name, only 2 to 64 letters without accents, numbers and underscores', ['{name}' => $shortcode])));
                continue;
            }
            try {
                $content = $file->getSize() > Common::config('customemoji', 'max_size') ? false : file_get_contents($file->getPathname());
                if ($content === false) {
                    throw new RuntimeException('The image is too large');
                }
                DB::wrapInTransaction(fn () => CustomEmoji::store(CustomEmoji::LOCAL, $shortcode, $content, category: $category));
            } catch (RuntimeException) {
                $form->get('images')->addError(new FormError(_m('{name} is too large or isn\'t an image', ['{name}' => $file->getClientOriginalName()])));
            }
        }
        return \count($form->getErrors(deep: true)) === 0;
    }
}
