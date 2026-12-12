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

namespace App\Test\Controller;

use App\Core\DB;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Formatting;
use Symfony\Component\Yaml\Yaml;
use App\Util\GNUsocialTestCase;
use InvalidArgumentException;
use Jchook\AssertThrows\AssertThrows;

class AdminTest extends GNUsocialTestCase
{
    use AssertThrows;

    private function doTest(array $setting, string $input, mixed $expected)
    {
        $client   = static::createClient();
        $file     = INSTALLDIR . '/social.local.yaml';
        $original = file_get_contents($file);
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'admin']));
        $old = Common::config(...$setting);
        try {
            $client->request('GET', '/panel');
            $client->submitForm('Set site setting', [
                'save_admin[setting]' => implode(':', $setting),
                'save_admin[value]'   => $input,
            ]);
            $this->assertResponseIsSuccessful();
            static::assertSame($expected, Yaml::parseFile($file)['parameters']['locals']['gnusocial'][$setting[0]][$setting[1]]);
        } finally {
            file_put_contents($file, $original);
            @unlink($file . '.orig');
            Common::setConfig($setting[0], $setting[1], $old, transient: true);
        }
    }

    public function testSiteString()
    {
        $this->doTest(['attachments', 'dir'], '/tmp/123/', '/tmp/123/');
    }

    public function testSiteInt()
    {
        $this->doTest(['attachments', 'file_quota'], '8388608', 8388608);
    }

    public function testSiteArray()
    {
        $this->doTest(['nickname', 'featured'], 'someone, someone_else', ['someone', 'someone_else']);
    }

    public function testSiteBoolTrue()
    {
        $this->doTest(['attachments', 'uploads'], 'true', true);
    }

    public function testSiteBoolFalse()
    {
        $this->doTest(['attachments', 'sanitize'], 'false', false);
    }

    public function testSiteInvalidSection()
    {
        $client = static::createClient();
        $client->request('GET', '/panel');
        $this->assertThrows(
            InvalidArgumentException::class,
            fn () => $client->submitForm('Set site setting', [
                'save_admin[setting]' => 'invalid:section',
                'save_admin[value]'   => 'false',
            ]),
        );
    }
}
