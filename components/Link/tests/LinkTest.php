<?php

declare(strict_types = 1);

namespace Component\Link\tests;

use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Component\Link\Link;

class LinkTest extends GNUsocialTestCase
{
    private function linkify(string $text): string
    {
        return (new Link())->replaceURLs($text);
    }

    public function testLinkify()
    {
        static::bootKernel();
        foreach ([
            'see https://example.org/a?b=c, ok'              => 'https://example.org/a?b=c',
            'at geo:48.198634,16.371648;crs=wgs84;u=40 now'  => 'geo:48.198634,16.371648;crs=wgs84;u=40',
            'at geo:48.2,16.3;label=a%20b;c=%C3%A9t now'     => 'geo:48.2,16.3;label=a%20b;c=%C3%A9t',
            'get magnet:?xt=urn now'                         => 'magnet:?xt=urn',
        ] as $text => $url) {
            static::assertStringContainsString("href=\"{$url}\"", $this->linkify($text), $text);
        }
        static::assertSame('javascript://example.org', $this->linkify('javascript://example.org'));
    }

    public function testLocalLinks()
    {
        static::bootKernel();
        $server = Common::config('site', 'server');
        static::assertStringContainsString('nofollow', $this->linkify('https://example.org/feed/public'));
        static::assertStringNotContainsString('nofollow', $this->linkify("https://{$server}/feed/public"));
        static::assertStringContainsString('class="attachment"', $this->linkify("https://{$server}/object/note/1/attachment/2"));
        static::assertStringContainsString('nofollow', $this->linkify("https://{$server}/there/is/nothing/here"));
    }

    public function testSchemes()
    {
        static::bootKernel();
        $old = Common::config('linkify', 'schemes');
        try {
            Common::setConfig('linkify', 'schemes', ['double_slash' => ['https']], transient: true);
            static::assertStringContainsString('href', $this->linkify('https://example.org'));
            static::assertSame('ftp://example.org', $this->linkify('ftp://example.org'));
            static::assertSame('tel:123', $this->linkify('tel:123'));
        } finally {
            Common::setConfig('linkify', 'schemes', $old, transient: true);
        }
    }

    public function testAllowedDomains()
    {
        static::bootKernel();
        static::assertTrue(Link::isAllowedDomain('https://example.org/x', 'plugin_embed'));
        static::assertFalse(Link::isAllowedDomain('not a url', 'plugin_embed'));
        try {
            Common::setConfig('plugin_embed', 'allowed_domains', ['(^|\.)example\.org$'], transient: true);
            Common::setConfig('plugin_embed', 'blocked_domains', ['^bad\.'], transient: true);
            static::assertTrue(Link::isAllowedDomain('https://www.example.org/x', 'plugin_embed'));
            static::assertFalse(Link::isAllowedDomain('https://bad.example.org/x', 'plugin_embed'));
            static::assertFalse(Link::isAllowedDomain('https://example.org.net/x', 'plugin_embed'));
        } finally {
            Common::setConfig('plugin_embed', 'allowed_domains', [], transient: true);
            Common::setConfig('plugin_embed', 'blocked_domains', [], transient: true);
        }
    }
}
