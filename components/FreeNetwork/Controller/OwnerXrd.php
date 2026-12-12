<?php

declare(strict_types = 1);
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

namespace Component\FreeNetwork\Controller;

/**
 * @package   WebFingerPlugin
 *
 * @author    James Walker <james@status.net>
 * @author    Mikael Nordfeldth <mmn@hethane.se>
 * @copyright 2010 StatusNet, Inc.
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

use App\Core\DB;
use function App\Core\I18n\_m;
use App\Core\ActorLocalRoles;
use App\Entity\Actor;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Component\FreeNetwork\Util\Discovery;
use Component\FreeNetwork\Util\WebfingerResource\WebfingerResourceActor;
use Component\FreeNetwork\Util\XrdController;
use Symfony\Component\HttpFoundation\Request;

class OwnerXrd extends XrdController
{
    protected string $default_mimetype = Discovery::XRD_MIMETYPE;
    private ?Actor $owner              = null;

    /**
     * Who to contact about this site: the one in the configuration, or otherwise the first operator
     */
    public function handle(Request $request): array
    {
        if (empty(Common::config('webfinger', 'owner'))) {
            $this->owner = DB::dql(
                'SELECT a FROM \App\Entity\Actor a WHERE a.is_local = true AND BIT_AND(a.roles, :operator) <> 0 ORDER BY a.id ASC',
                ['operator' => ActorLocalRoles::OPERATOR],
                options: ['limit' => 1],
            ) ?? throw new ClientException(_m('This site has no owner'), 404);
        }
        return parent::handle($request);
    }

    protected function setXRD(): void
    {
        if (\is_null($this->owner)) {
            $this->xrd->subject = Discovery::normalize(Common::config('webfinger', 'owner'));
            return;
        }
        $resource           = new WebfingerResourceActor($this->owner);
        $this->xrd->subject = $resource->reconstructAcct();
        $this->xrd->aliases = $resource->getAliases();
        $resource->updateXRD($this->xrd);
    }
}
