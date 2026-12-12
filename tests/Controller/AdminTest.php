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
use App\Core\GNUsocial;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Form\SiteSettings;
use App\Util\GNUsocialTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Yaml\Yaml;

class AdminTest extends GNUsocialTestCase
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $expected the settings that should have changed, if valid
     */
    private function doTest(string $category, array $input, ?array $expected): void
    {
        $client   = static::createClient();
        $file     = INSTALLDIR . '/social.local.yaml';
        $original = file_get_contents($file);
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'admin']));
        $old = [];
        foreach (array_keys($input) as $key) {
            $old[$key] = Common::config(...explode('-', $key));
        }
        try {
            $crawler = $client->request('GET', '/panel');
            $form    = $crawler->filter("form[name=save_site_{$category}]")->form();
            foreach ($input as $key => $value) {
                $field = $form["save_site_{$category}[{$key}]"];
                foreach (\is_array($field) ? array_map(null, $field, $value) : [[$field, $value]] as [$one, $to]) {
                    if ($one instanceof ChoiceFormField && \is_bool($to)) {
                        $to ? $one->tick() : $one->untick();
                    } else {
                        $one->setValue($to);
                    }
                }
            }
            $client->submit($form);
            if (\is_null($expected)) {
                static::assertResponseStatusCodeSame(200);
                static::assertSelectorExists("#settings-{$category}-details[open] .form-error");
                static::assertStringEqualsFile($file, $original);
                return;
            }
            static::assertResponseStatusCodeSame(302);
            $before = Yaml::parse($original)['parameters']['locals']['gnusocial'];
            $after  = Yaml::parseFile($file)['parameters']['locals']['gnusocial'];
            static::assertSame(GNUsocial::mergeConfig($before, $expected), $after);
            foreach ($expected as $section => $settings) {
                foreach ($settings as $setting => $value) {
                    static::assertSame($value, $after[$section][$setting]);
                }
            }
            $client->followRedirect();
            static::assertSelectorExists("#settings-{$category}-details[open]");
            static::assertSelectorExists("#settings-{$category}-details [role=status]");
        } finally {
            file_put_contents($file, $original);
            @unlink($file . '.orig');
            foreach ($old as $key => $value) {
                [$section, $setting] = explode('-', $key);
                Common::setConfig($section, $setting, $value, transient: true);
            }
        }
    }

    public function testFieldsExist()
    {
        $client = static::createClient();
        $client->request('GET', '/panel');
        static::assertResponseRedirects();
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'admin']));
        $crawler = $client->request('GET', '/panel');
        static::assertResponseIsSuccessful();
        $defaults = Common::getConfigDefaults();
        foreach (SiteSettings::categories() as $id => $category) {
            foreach (array_keys($category['fields']) as $key) {
                [$section, $setting] = explode(':', $key);
                static::assertArrayHasKey($setting, $defaults[$section] ?? [], $key);
                static::assertGreaterThan(0, $crawler->filter("[name^='save_site_{$id}[{$section}-{$setting}]']")->count(), $key);
            }
        }
        // Text with a fixed set of values isn't text
        static::assertSame('checkbox', $crawler->filter('[name="save_site_access[site-private]"]')->attr('type'));
        static::assertSame('select', $crawler->filter('[name="save_site_general[site-language]"]')->nodeName());
    }

    public function testNothingChanged()
    {
        $this->doTest('remote_media', [], []);
    }

    public function testText()
    {
        $this->doTest('general', ['site-name' => 'My: "site"', 'site-email' => ''], ['site' => ['name' => 'My: "site"']]);
    }

    public function testSizes()
    {
        $this->doTest('attachments', ['attachments-file_quota' => '8', 'attachments-user_quota' => ''], ['attachments' => ['file_quota' => 8388608, 'user_quota' => false]]);
    }

    public function testLists()
    {
        $this->doTest('access', ['nickname-blacklisted' => "doc\n\n some one \r\ndoc"], ['nickname' => ['blacklisted' => ['doc', 'some one']]]);
        $this->doTest('remote_media', ['plugin_store_remote_media-allowed_mimetypes' => [true, false, false]], ['plugin_store_remote_media' => ['allowed_mimetypes' => ['image']]]);
    }

    public function testCheckboxes()
    {
        $this->doTest('attachments', ['attachments-sanitize' => true], ['attachments' => ['sanitize' => true]]);
        $this->doTest('general', ['site-detect_language' => false], ['site' => ['detect_language' => false]]);
    }

    public function testInvalid()
    {
        $this->doTest('feeds', ['feeds-entries_per_page' => '0'], null);
        $this->doTest('general', ['site-email' => 'not an email'], null);
        $this->doTest('attachments', ['attachments-file_quota' => ''], null);
        $this->doTest('access', ['password-min_length' => '20', 'password-max_length' => '10'], null);
        $this->doTest('previews', ['plugin_embed-blocked_domains' => "example\\.org\n(["], null);
    }

    public function testDefaultsAreNotStored()
    {
        $file     = INSTALLDIR . '/social.local.yaml';
        $original = file_get_contents($file);
        $old      = Common::config('feeds', 'entries_per_page');
        try {
            Common::setConfigs(['feeds' => ['entries_per_page' => 7]]);
            static::assertSame(['entries_per_page' => 7], Yaml::parseFile($file)['parameters']['locals']['gnusocial']['feeds']);
            Common::setConfigs(['feeds' => ['entries_per_page' => Common::getConfigDefaults()['feeds']['entries_per_page']]]);
            static::assertArrayNotHasKey('feeds', Yaml::parseFile($file)['parameters']['locals']['gnusocial']);
        } finally {
            file_put_contents($file, $original);
            @unlink($file . '.orig');
            Common::setConfig('feeds', 'entries_per_page', $old, transient: true);
        }
    }

    public function testMergeConfig()
    {
        static::assertSame(
            ['a' => ['b' => ['x'], 'c' => ['d' => 1, 'e' => 3]], 'f' => [], 'g' => 4],
            GNUsocial::mergeConfig(['a' => ['b' => ['x', 'y'], 'c' => ['d' => 1, 'e' => 2]], 'f' => [1], 'g' => null], ['a' => ['b' => ['x'], 'c' => ['e' => 3]]], ['f' => [], 'g' => 4]),
        );
    }
}
