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

namespace Plugin\CustomEmoji\Entity;

use App\Core\DB;
use App\Core\Entity;
use App\Core\Router;
use App\Util\Common;
use DateTimeInterface;
use finfo;
use RuntimeException;

/**
 * An image that's shown in place of its name between colons. Each server has its own, so the same name can be something else
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class CustomEmoji extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private string $host = '';
    private string $shortcode;
    private ?string $category = null;
    private ?string $url      = null;
    private string $filename;
    private string $mimetype;
    private DateTimeInterface $created;
    private DateTimeInterface $modified;

    public function setHost(string $host): self
    {
        $this->host = $host;
        return $this;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function setShortcode(string $shortcode): self
    {
        $this->shortcode = $shortcode;
        return $this;
    }

    public function getShortcode(): string
    {
        return $this->shortcode;
    }

    public function setCategory(?string $category): self
    {
        $this->category = $category;
        return $this;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function setUrl(?string $url): self
    {
        $this->url = $url;
        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setFilename(string $filename): self
    {
        $this->filename = $filename;
        return $this;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function setMimetype(string $mimetype): self
    {
        $this->mimetype = $mimetype;
        return $this;
    }

    public function getMimetype(): string
    {
        return $this->mimetype;
    }

    public function setCreated(DateTimeInterface $created): self
    {
        $this->created = $created;
        return $this;
    }

    public function getCreated(): DateTimeInterface
    {
        return $this->created;
    }

    public function setModified(DateTimeInterface $modified): self
    {
        $this->modified = $modified;
        return $this;
    }

    public function getModified(): DateTimeInterface
    {
        return $this->modified;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    /**
     * Ours, rather than those of another server
     */
    public const LOCAL = '';

    /**
     * Those that browsers can show
     */
    public const MIMETYPES = ['image/png', 'image/apng', 'image/gif', 'image/webp', 'image/avif', 'image/jpeg', 'image/svg+xml'];

    public static function path(string $filename): string
    {
        return rtrim(Common::config('customemoji', 'dir'), '/') . '/' . $filename;
    }

    /**
     * Our copy of the image
     */
    public function getImageUrl(int $type = Router::ABSOLUTE_PATH): string
    {
        return Router::url('custom_emoji', ['filename' => $this->getFilename()], $type);
    }

    /**
     * Those of ours, in the order in which they're shown
     *
     * @return self[]
     */
    public static function getLocal(): array
    {
        return DB::findBy(self::class, ['host' => self::LOCAL], order_by: ['category' => 'ASC', 'shortcode' => 'ASC']);
    }

    /**
     * Add one, or replace the one with that name
     *
     * @throws RuntimeException if it can't be used
     */
    public static function store(string $host, string $shortcode, string $image, ?string $url = null, ?string $category = null): void
    {
        $mimetype = (new finfo(\FILEINFO_MIME_TYPE))->buffer($image);
        if (!\in_array($mimetype, self::MIMETYPES)) {
            throw new RuntimeException("{$mimetype} isn't a supported image");
        }
        if (\strlen($image) > Common::config('customemoji', 'max_size')) {
            throw new RuntimeException('The image is too large');
        }
        $filename = hash('sha256', $image);
        $path     = self::path($filename);
        if (!is_file($path)) {
            if (!is_dir($dir = \dirname($path)) && !@mkdir($dir, recursive: true) && !is_dir($dir)) {
                throw new RuntimeException("Can't create {$dir}");
            }
            // It may be asked for while it's being written
            $temporary = $path . '.' . bin2hex(random_bytes(4));
            if (file_put_contents($temporary, $image) === false || !rename($temporary, $path)) {
                throw new RuntimeException("Can't write {$path}");
            }
        }
        $old = DB::findOneBy(self::class, ['host' => $host, 'shortcode' => $shortcode], return_null: true);
        // Many notes with the same one can be arriving at the same time
        DB::getConnection()->executeStatement(
            <<<'EOF'
                INSERT INTO custom_emoji (host, shortcode, category, url, filename, mimetype, created, modified)
                VALUES (:host, :shortcode, :category, :url, :filename, :mimetype, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                ON CONFLICT (host, shortcode) DO UPDATE
                SET category = EXCLUDED.category, url = EXCLUDED.url, filename = EXCLUDED.filename, mimetype = EXCLUDED.mimetype, modified = EXCLUDED.modified
                EOF,
            ['host' => $host, 'shortcode' => $shortcode, 'category' => $category, 'url' => $url, 'filename' => $filename, 'mimetype' => $mimetype],
        );
        if (!\is_null($old)) {
            $old_filename = $old->getFilename();
            DB::refresh($old);
            self::removeFile($old_filename);
        }
    }

    public function delete(): void
    {
        DB::remove($this);
        DB::flush();
        self::removeFile($this->getFilename());
    }

    /**
     * Unless another one has the same image
     */
    private static function removeFile(string $filename): void
    {
        if (DB::count(self::class, ['filename' => $filename]) === 0 && is_file($path = self::path($filename))) {
            unlink($path);
        }
    }

    public static function schemaDef(): array
    {
        return [
            'name'        => 'custom_emoji',
            'description' => 'Images to use in notes and names, ours and those of other servers',
            'fields'      => [
                'host'      => ['type' => 'varchar', 'length' => 255, 'not null' => true, 'default' => '', 'description' => 'the server it belongs to, empty if it is ours'],
                'shortcode' => ['type' => 'varchar', 'length' => 128, 'not null' => true, 'description' => 'its name, without the colons'],
                'category'  => ['type' => 'varchar', 'length' => 64, 'description' => 'to group them when choosing one'],
                'url'       => ['type' => 'text', 'description' => 'where the image was downloaded from'],
                'filename'  => ['type' => 'varchar', 'length' => 64, 'not null' => true, 'description' => 'SHA-256 of the image, which is the name of our copy'],
                'mimetype'  => ['type' => 'varchar', 'length' => 64, 'not null' => true, 'description' => 'type of the image'],
                'created'   => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
                'modified'  => ['type' => 'timestamp', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was modified'],
            ],
            'primary key' => ['host', 'shortcode'],
            'indexes'     => [
                'custom_emoji_filename_idx' => ['filename'],
            ],
        ];
    }
}
