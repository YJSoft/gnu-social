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
use App\Core\Router;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * What software this is and what it supports, for other servers and for those who count them
 *
 * @see https://nodeinfo.diaspora.software/ and FEP-f1d5
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class NodeInfo extends Controller
{
    private const SCHEMA = 'http://nodeinfo.diaspora.software/ns/schema/2.0';

    public function discovery(Request $request): JsonResponse
    {
        return new JsonResponse(['links' => [['rel' => self::SCHEMA, 'href' => Router::url('activitypub_nodeinfo', type: Router::ABSOLUTE_URL)]]]);
    }

    public function show(Request $request): JsonResponse
    {
        return new JsonResponse([
            'version'           => '2.0',
            'software'          => ['name' => 'gnusocial', 'version' => GNUSOCIAL_VERSION],
            'protocols'         => ['activitypub'],
            'services'          => ['inbound' => [], 'outbound' => []],
            'openRegistrations' => !Common::config('site', 'closed'),
            'usage'             => [
                'users'      => ['total' => DB::count(LocalUser::class, [])],
                'localPosts' => DB::count(Note::class, ['is_local' => true]),
            ],
            'metadata' => [
                'nodeName'        => Common::config('site', 'name'),
                'nodeDescription' => '',
            ],
        ], headers: ['Content-Type' => 'application/json; profile="' . self::SCHEMA . '#"; charset=utf-8']);
    }
}
