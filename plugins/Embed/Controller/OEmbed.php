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

/**
 * Embed plugin implementation for GNU social
 *
 * @package   GNUsocial
 *
 * @author    Craig Andrews <candrews@integralblue.com>
 * @author    Mikael Nordfeldth <mmn@hethane.se>
 * @author    hannes
 * @author    Diogo Cordeiro <diogo@fc.up.pt>
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2019 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\Embed\Controller;

use App\Core\Controller;
use App\Core\DB;
use function App\Core\I18n\_m;
use App\Core\Router;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Component\Attachment\Entity\Attachment;
use Component\Attachment\Entity\AttachmentToNote;
use SimpleXMLElement;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;

/**
 * Embed provider implementation, as per https://oembed.com
 *
 * This class handles all /main/oembed requests.
 *
 * @copyright 2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class OEmbed extends Controller
{
    // The pages we can provide data for
    public const ROUTES = ['note_view', 'note_attachment_show', 'note_attachment_view'];

    private const DEFAULT_WIDTH = 500;

    /**
     * Handle OEmbed server requests
     */
    public function handle(Request $request): Response
    {
        $url    = $this->string('url') ?: throw new ClientException(_m('No URL given.'), 400);
        $format = $this->string('format') ?? 'json';
        if (!\in_array($format, ['json', 'xml'])) {
            return new Response(_m('Unsupported format: {format}', ['{format}' => $format]), Response::HTTP_NOT_IMPLEMENTED, ['Content-Type' => 'text/plain']); // As mandated by the specification
        }

        // Router::sanitizeLocalURL would only give null, but we don't need the rest of it
        $path = parse_url($url, \PHP_URL_PATH);
        if (strcasecmp(parse_url($url, \PHP_URL_HOST) ?: '', $request->getHost()) !== 0 || !\is_string($path)) {
            throw new ClientException(_m('Embed data is only provided for URLs of this site.'), 404);
        }
        try {
            $match = Router::match($path);
        } catch (RoutingException) {
            $match = ['_route' => null];
        }

        $data = match ($match['_route']) {
            'note_view'                                    => $this->note($this->getNote($match['note_id'])),
            'note_attachment_show', 'note_attachment_view' => $this->attachment($this->getNote($match['note_id']), (int) $match['attachment_id']),
            default                                        => throw new ClientException(_m('There is no embed data for that URL.'), 404),
        };

        if ($format === 'json') {
            return new JsonResponse($data);
        }
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="utf-8" standalone="yes"?><oembed/>');
        foreach ($data as $name => $value) {
            $xml->{$name} = (string) $value; // Escapes it, as opposed to `addChild`
        }
        return new Response($xml->asXML(), headers: ['Content-Type' => 'text/xml; charset=utf-8']);
    }

    /**
     * Whoever asks for this is some other site, so only what's public can be shown
     */
    private function getNote(string $public_id): Note
    {
        $note = DB::findOneBy(Note::class, ['id' => Note::idFromPublic($public_id)], return_null: true) ?? throw new ClientException(_m('No such note.'), 404);
        if (!$note->isVisibleTo(null)) {
            throw new ClientException(_m('You don\'t have permissions to view this note.'), 401);
        }
        return $note;
    }

    /**
     * @return array<string, null|int|string>
     */
    private function common(Note $note, string $type, string $title): array
    {
        $author = $note->getActor();
        return [
            'version'       => '1.0',
            'type'          => $type,
            'title'         => $title,
            'author_name'   => $author->getBestName(),
            'author_url'    => $author->getUrl(Router::ABSOLUTE_URL),
            'provider_name' => Common::config('site', 'name'),
            'provider_url'  => Router::url('root', type: Router::ABSOLUTE_URL),
        ];
    }

    /**
     * The size, respecting the limits that were requested
     *
     * @return array{int, int}
     */
    private function fit(int $width, int $height): array
    {
        $ratio = min(1, max($this->int('maxwidth') ?? $width, 1) / $width, max($this->int('maxheight') ?? $height, 1) / $height);
        return [max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))];
    }

    /**
     * @return array<string, null|int|string>
     */
    private function note(Note $note): array
    {
        $author = $note->getActor();
        $esc    = fn (string $s) => htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE);
        $data   = $this->common($note, 'rich', $note->getTitle() ?? _m('Note by {nickname}', ['{nickname}' => $author->getBestName()]));
        // This was sanitized when the note was created
        $data['html'] = '<blockquote cite="' . $esc($note->getUrl()) . '">' . ($note->getRendered() ?? '')
            . '<footer><a href="' . $esc($data['author_url']) . '">' . $esc($data['author_name']) . '</a>, '
            . '<a href="' . $esc($note->getUrl()) . '"><time datetime="' . $note->getCreated()->format(\DATE_ATOM) . '">' . $note->getCreated()->format('Y-m-d H:i') . '</time></a></footer></blockquote>';
        $data['width']  = min(self::DEFAULT_WIDTH, max($this->int('maxwidth') ?? self::DEFAULT_WIDTH, 1));
        $data['height'] = null; // Depends on the contents

        foreach ($note->getAttachments() as $attachment) {
            if ($this->addThumbnail($data, $note, $attachment)) {
                break;
            }
        }
        return $data;
    }

    /**
     * @param array<string, null|int|string> $data
     */
    private function addThumbnail(array &$data, Note $note, Attachment $attachment): bool
    {
        $thumbnail = $attachment->getThumbnail('medium');
        if (\is_null($thumbnail)) {
            return false;
        }
        [$width, $height] = [$thumbnail->getWidth(), $thumbnail->getHeight()];
        if ($this->fit($width, $height) !== [$width, $height]) {
            return false; // Thumbnails also have to respect the limits
        }
        $data['thumbnail_url']    = Router::url('note_attachment_thumbnail', ['note_id' => $note->getUuid(), 'attachment_id' => $attachment->getId(), 'size' => 'medium'], Router::ABSOLUTE_URL);
        $data['thumbnail_width']  = $width;
        $data['thumbnail_height'] = $height;
        return true;
    }

    /**
     * @return array<string, null|int|string>
     */
    private function attachment(Note $note, int $attachment_id): array
    {
        $attachment = DB::findOneBy(Attachment::class, ['id' => $attachment_id], return_null: true);
        if (\is_null($attachment) || DB::count(AttachmentToNote::class, ['attachment_id' => $attachment_id, 'note_id' => $note->getId()]) === 0) {
            throw new ClientException(_m('No such attachment.'), 404);
        }
        // Photos need to have a known size
        $is_photo = str_starts_with($attachment->getMimetype() ?? '', 'image/') && $attachment->getWidth() > 0 && $attachment->getHeight() > 0 && !\is_null($attachment->getFilename());
        $data     = $this->common($note, $is_photo ? 'photo' : 'link', $attachment->getBestTitle($note));
        if ($is_photo) {
            $data['url']                      = $attachment->getUrl($note);
            [$data['width'], $data['height']] = $this->fit($attachment->getWidth(), $attachment->getHeight());
        }
        $this->addThumbnail($data, $note, $attachment);
        return $data;
    }
}
