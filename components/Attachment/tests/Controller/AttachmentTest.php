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

namespace Component\Attachment\tests\Controller;

use App\Core\DB\DB;
use App\Util\GNUsocialTestCase;
use Component\Attachment\Entity\Attachment;
use Component\Attachment\Entity\AttachmentToNote;

class AttachmentTest extends GNUsocialTestCase
{
    public function testNoAttachmentID()
    {
        // This calls static::bootKernel(), and creates a "client" that is acting as the browser
        $client = static::createClient();
        //$client->request('GET', '/attachment');
        //$this->assertResponseStatusCodeSame(404);
        $client->request('GET', '/object/note/1/attachment/-1');
        $this->assertResponseStatusCodeSame(404);
        $client->request('GET', '/object/note/1/attachment/asd');
        $this->assertResponseStatusCodeSame(404);
        $client->request('GET', '/object/note/1/attachment/0');
        // In the meantime, throwing ClientException doesn't actually result in the reaching the UI, as it's intercepted
        // by the helpful framework that displays the stack traces and such. This should be easily fixable when we have
        // our own error pages
        $this->assertResponseStatusCodeSame(500); // TODO (exception page) 404
        $this->assertSelectorTextContains('.stacktrace', 'No such attachment.');
    }

    private function testAttachment(string $suffix = '')
    {
        $client        = static::createClient();
        $attachment_id = DB::findOneBy(Attachment::class, ['filehash' => '5d8ee7ead51a28803b4ee5cb2306a0b90b6ba570f1e5bcc2209926f6ab08e7ea'])->getId();
        $note_id       = DB::findOneBy(AttachmentToNote::class, ['attachment_id' => $attachment_id])->getNoteId();
        $crawler       = $client->request('GET', "/object/note/{$note_id}/attachment/{$attachment_id}{$suffix}");
    }

    public function testAttachmentShow()
    {
        $this->testAttachment();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('figure figcaption', 'image.jpg');
    }

    public function testAttachmentView()
    {
        $this->testAttachment('/view');
        $this->assertResponseIsSuccessful();
    }

    public function testAttachmentDownload()
    {
        $this->testAttachment('/download');
        $this->assertResponseIsSuccessful();
    }

    public function testAttachmentThumbnailSmall()
    {
        $this->testAttachment('/thumbnail/small');
        $this->assertResponseIsSuccessful();
    }

    public function testAttachmentThumbnailMedium()
    {
        $this->testAttachment('/thumbnail/medium');
        $this->assertResponseIsSuccessful();
    }

    public function testAttachmentThumbnailBig()
    {
        $this->testAttachment('/thumbnail/big');
        $this->assertResponseIsSuccessful();
    }
}
