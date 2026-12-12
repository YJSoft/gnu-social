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
use function App\Core\I18n\_m;
use App\Util\Exception\ClientException;
use Plugin\CustomEmoji\Entity\CustomEmoji;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Our copy of the images
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Image extends Controller
{
    /**
     * @throws ClientException
     */
    public function show(string $filename): Response
    {
        $emoji = DB::findBy(CustomEmoji::class, ['filename' => $filename], limit: 1)[0] ?? null;
        if (\is_null($emoji) || !is_file($path = CustomEmoji::path($filename))) {
            throw new ClientException(_m('No such emoji.'), 404);
        }
        $response = new BinaryFileResponse($path, headers: [
            'Content-Type' => $emoji->getMimetype(),
            // An SVG can have scripts, so don't let it do anything if it's opened on its own
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options'  => 'nosniff',
        ]);
        // The address depends on the content, so it never changes
        $response->setPublic()->setMaxAge(31536000)->setImmutable();
        $response->headers->set('Access-Control-Allow-Origin', '*'); // Some applications need it
        return $response;
    }
}
