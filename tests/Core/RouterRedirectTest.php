<?php

declare(strict_types = 1);

namespace App\Test\Core;

use App\Core\Router;
use PHPUnit\Framework\TestCase;

class RouterRedirectTest extends TestCase
{
    public function testIsAbsolute()
    {
        foreach (['/', '/feed/public?page=2#note-anchor-1', '/search?q=https://example.com', '/a:80', 'feed/public'] as $url) {
            static::assertFalse(Router::isAbsolute($url), $url);
        }
        foreach (['https://example.com', '//example.com', '/\\\\example.com', '\\\\\\\\example.com', "/\t/example.com", ' //example.com', 'javascript:alert(1)', 'https:example.com'] as $url) {
            static::assertTrue(Router::isAbsolute($url), $url);
        }
    }
}
