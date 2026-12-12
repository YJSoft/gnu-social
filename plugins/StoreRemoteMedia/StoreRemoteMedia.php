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

namespace Plugin\StoreRemoteMedia;

use App\Core\DB;
use App\Core\Event;

use App\Core\GSFile;
use App\Core\HTTPClient;
use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Modules\Plugin;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\DuplicateFoundException;
use App\Util\Exception\FileNotAllowedException;
use App\Util\Exception\ServerException;
use App\Util\Exception\TemporaryFileException;
use App\Util\TemporaryFile;
use Component\Attachment\Entity\AttachmentThumbnail;
use Component\Attachment\Entity\AttachmentToLink;
use Component\Attachment\Entity\AttachmentToNote;
use Component\Link\Entity\Link;
use Component\Link\Link as LinkComponent;
use EventResult;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The StoreRemoteMedia plugin downloads remotely attached files to local server.
 *
 * @package   GNUsocial
 *
 * @author    Mikael Nordfeldth
 * @author    Stephen Paul Weber
 * @author    Mikael Nordfeldth
 * @author    Miguel Dantas
 * @author    Diogo Peralta Cordeiro
 * @copyright 2015-2016, 2019-2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class StoreRemoteMedia extends Plugin
{
    public static function version(): string
    {
        return '3.0.0';
    }

    // Whether to maintain a copy of the original media or only a thumbnail of it
    private function getStoreOriginal(): bool
    {
        return Common::config('plugin_store_remote_media', 'store_original');
    }

    private function getMaxFileSize(): int
    {
        return min(Common::config('plugin_store_remote_media', 'max_file_size'), Common::config('attachments', 'file_quota'));
    }

    private function getSmartCrop(): bool
    {
        return Common::config('plugin_store_remote_media', 'smart_crop');
    }

    /**
     * @throws DuplicateFoundException
     * @throws ServerException
     * @throws TemporaryFileException
     */
    public function onNewLinkFromNote(Link $link, Note $note): EventResult
    {
        // Embed is the plugin to handle these
        if ($link->getMimetypeMajor() === 'text') {
            return Event::next;
        }

        // Is this URL trusted?
        if (!LinkComponent::isAllowedDomain($link->getUrl(), 'plugin_store_remote_media')) {
            Log::info("Blocked URL ({$link->getUrl()}) in StoreRemoteMedia->onNewLinkFromNote.");
            return Event::next;
        }

        // Have we handled it already?
        $attachment_to_link = DB::find(
            AttachmentToLink::class,
            ['link_id' => $link->getId()],
        );

        // If it was handled already
        // XXX: Maybe it would be interesting to have retroactive application of $this->getOriginal here
        if (!\is_null($attachment_to_link)) {
            // Relate the note with the existing attachment
            $this->attachToNote($attachment_to_link->getAttachmentId(), $note, self::getTitle($link->getUrl(), []));
            DB::flush();
            return Event::stop;
        } else {
            // Validate if the URL really does point to a remote image
            $head = HTTPClient::head($link->getUrl());
            try {
                $headers = $head->getHeaders();
            } catch (ClientExceptionInterface|RedirectionExceptionInterface|ServerExceptionInterface|TransportExceptionInterface $e) {
                Log::debug('StoreRemoteMedia->onNewLinkFromNote@HTTPHead->getHeaders: ' . $e->getMessage(), [$e]);
                return Event::next;
            }

            if (!$this->isAllowedMimetype($headers['content-type'][0] ?? null)) {
                Log::debug("Not downloading {$link->getUrl()} in StoreRemoteMedia->onNewLinkFromNote, due to its type: " . ($headers['content-type'][0] ?? 'unknown'));
                return Event::next;
            }

            // Does it respect the file quota?
            $file_size = $headers['content-length'][0] ?? null;
            $max_size  = $this->getMaxFileSize();
            if (\is_null($file_size) || $file_size > $max_size) {
                Log::debug("Went to download remote media of size {$file_size} but the plugin's filesize limit is {$max_size} so we aborted in StoreRemoteMedia->onNewLinkFromNote.");
                return Event::next;
            }

            // Retrieve media
            try {
                $get_response = HTTPClient::get($link->getUrl());
                $media        = $get_response->getContent();
                $headers      = $get_response->getHeaders();
                $mimetype     = isset($headers['content-type'][0]) ? GSFile::mimetypeBare($headers['content-type'][0]) : null;
                unset($get_response);
            } catch (ClientExceptionInterface|RedirectionExceptionInterface|ServerExceptionInterface|TransportExceptionInterface $e) {
                Log::info("Failed to download {$link->getUrl()} in StoreRemoteMedia->onNewLinkFromNote: {$e->getMessage()}");
                return Event::next;
            }

            // Ensure we still want to handle it
            if ($mimetype != $link->getMimetype()) {
                $link->setMimetype($mimetype);
                DB::persist($link);
                DB::flush();
                if (!$this->isAllowedMimetype($mimetype)) {
                    return Event::next;
                }
            }

            // We can ignore empty files safely, the user can guess them (:
            if (!empty($media)) {
                // Create an attachment for this
                $temp_file = new TemporaryFile();
                $temp_file->write($media);
                try {
                    $attachment = GSFile::storeFileAsAttachment($temp_file);
                } catch (FileNotAllowedException $e) {
                    Log::info("Not storing {$link->getUrl()} in StoreRemoteMedia->onNewLinkFromNote: {$e->getMessage()}");
                    return Event::next;
                }

                // Relate the link with the attachment
                DB::persist(AttachmentToLink::create([
                    'link_id'       => $link->getId(),
                    'attachment_id' => $attachment->getId(),
                ]));

                // Relate the note with the attachment
                $this->attachToNote($attachment->getId(), $note, self::getTitle($link->getUrl(), $headers));

                DB::flush();

                // Should we create a thumb and delete the original file?
                if (!$this->getStoreOriginal()) {
                    AttachmentThumbnail::getOrCreate(
                        attachment: $attachment,
                        size: 'medium',
                        crop: $this->getSmartCrop(),
                    );
                    $attachment->deleteStorage();
                }
            }

            return Event::stop;
        }
    }

    private function isAllowedMimetype(?string $mimetype): bool
    {
        if (\is_null($mimetype)) {
            return false;
        }
        $allowed = Common::config('plugin_store_remote_media', 'allowed_mimetypes');
        return \in_array(GSFile::mimetypeBare($mimetype), $allowed) || \in_array(GSFile::mimetypeMajor($mimetype), $allowed);
    }

    /**
     * The name the remote server gave to the file, or otherwise the one in the URL
     *
     * @param array<string, string[]> $headers
     */
    public static function getTitle(string $url, array $headers): ?string
    {
        $disposition = $headers['content-disposition'][0] ?? '';
        $title       = null;
        if (preg_match("/;\\s*filename\\*\\s*=\\s*UTF-8'[^']*'([^;\\s]+)/i", $disposition, $matches)) {
            $title = rawurldecode($matches[1]);
        } elseif (preg_match('/;\s*filename\s*=\s*(?:"((?:[^"\\\]|\\\.)*)"|([^;\s]+))/i', $disposition, $matches)) {
            $title = $matches[2] ?? stripslashes($matches[1]);
        }
        if (\is_null($title) || !mb_check_encoding($title, 'UTF-8') || trim(basename($title)) === '') {
            $title = rawurldecode(parse_url($url, \PHP_URL_PATH) ?: '');
        }
        // Never trust it to be just a name
        $title = trim(preg_replace('/[[:cntrl:]]/u', '', basename(str_replace('\\', '/', mb_scrub($title)))));
        return $title === '' ? null : mb_substr($title, 0, 191);
    }

    private function attachToNote(int $attachment_id, Note $note, ?string $title): void
    {
        $key = ['attachment_id' => $attachment_id, 'note_id' => $note->getId()];
        if (DB::count(AttachmentToNote::class, $key) === 0) {
            DB::persist(AttachmentToNote::create([...$key, 'title' => $title]));
        }
    }

    /**
     * Event raised when GNU social polls the plugin for information about it.
     * Adds this plugin's version information to $versions array
     *
     * @param array $versions inherited from parent
     */
    public function onPluginVersion(array &$versions): EventResult
    {
        $versions[] = [
            'name'     => 'StoreRemoteMedia',
            'version'  => $this->version(),
            'author'   => 'Mikael Nordfeldth, Diogo Peralta Cordeiro',
            'homepage' => GNUSOCIAL_PROJECT_URL,
            'description', // TRANS: Plugin description. => _m('Plugin for downloading remotely attached files to local server.'),
        ];
        return Event::next;
    }
}
