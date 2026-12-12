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

namespace Plugin\Cover;

use App\Core\DB;
use App\Core\Event;
use App\Core\Modules\Plugin;
use App\Core\Router;
use App\Util\Common;
use App\Entity\Actor;
use App\Util\Formatting;
use App\Util\Nickname;
use EventResult;
use Plugin\Cover\Entity\Cover as CoverEntity;
use Plugin\Cover\Controller as C;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cover plugin main class
 *
 * @package  GNUsocial
 * @category CoverPlugin
 *
 * @author    Daniel Brandao <up201705812@fe.up.pt>
 * @copyright 2020 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Cover extends Plugin
{
    /**
     * Map URLs to actions
     */
    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('settings_profile_cover', 'settings/cover', [Controller\Cover::class, 'coverSettings']);
        $r->connect('cover', '/@{nickname<' . Nickname::DISPLAY_FMT . '>}/cover', [Controller\Cover::class, 'cover']);
        return Event::next;
    }

    /**
     * @param SettingsTabsType $tabs
     */
    public function onPopulateSettingsTabs(Request $request, string $section, &$tabs): EventResult
    {
        if ($section === 'profile') {
            $tabs[] = [
                'title'      => 'Cover',
                'desc'       => 'Change your cover.',
                'id'         => 'settings-cover',
                'controller' => C\Cover::coverSettings($request),
            ];
        }
        return Event::next;
    }

    /**
     * Show it in the profile
     *
     * @param array{actor: ?Actor} $vars
     * @param string[]             $res
     */
    public function onAppendCardProfile(array $vars, array &$res): EventResult
    {
        $actor = $vars['actor'];
        if ($actor?->getIsLocal() && !\is_null($cover = CoverEntity::getByActorId($actor->getId()))) {
            $res[] = Formatting::twigRenderFile('cover/view.html.twig', [
                // The last parameter is for browsers to not keep showing the old one
                'vars' => ['img' => Router::url('cover', ['nickname' => $actor->getNickname(), 'v' => $cover->getModified()->getTimestamp()], Router::ABSOLUTE_PATH)],
            ]);
        }
        return Event::next;
    }
}
