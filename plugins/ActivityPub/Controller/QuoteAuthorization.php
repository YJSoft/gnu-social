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
use App\Core\VisibilityScope;
use App\Entity\Note;
use App\Util\Exception\NoSuchNoteException;
use Plugin\ActivityPub\Entity\ActivitypubQuoteAuthorization;
use Plugin\ActivityPub\Util\TypeResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * What other servers ask for to know that a quote of one of our notes was allowed
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class QuoteAuthorization extends Controller
{
    public function show(Request $request, string $uuid): TypeResponse
    {
        $authorization = DB::findOneBy(ActivitypubQuoteAuthorization::class, ['uuid' => $uuid], return_null: true);
        $note          = \is_null($authorization) ? null : DB::findOneBy(Note::class, ['id' => $authorization->getNoteId()], return_null: true);
        if ($note?->getScope() !== VisibilityScope::EVERYWHERE) {
            throw new NoSuchNoteException();
        }
        return new TypeResponse(json_encode($authorization->toArray(), \JSON_UNESCAPED_SLASHES));
    }
}
