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

namespace App\Tests\Util;

use App\Util\HTML;
use App\Test\AssertThrows;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use TypeError;

class HTMLTest extends WebTestCase
{
    use AssertThrows;

    public function testHTML()
    {
        static::assertSame('', HTML::html(''));
        static::assertSame('<a></a>', HTML::html(['a' => '']));
        static::assertSame("<div>\n  <p></p>\n</div>", HTML::html(['div' => ['p' => '']]));
        static::assertSame("<div>\n  <div>\n    <p></p>\n  </div>\n</div>", HTML::html(['div' => ['div' => ['p' => '']]]));
        static::assertSame("<div>\n  <div>\n    <div>\n      <p></p>\n    </div>\n  </div>\n</div>", HTML::html(['div' => ['div' => ['div' => ['p' => '']]]]));
        static::assertSame('<a href="test"><p></p></a>', HTML::html(['a' => ['attrs' => ['href' => 'test'], 'p' => '']]));
        static::assertSame('<a><p>foo</p><br></a>', HTML::html(['a' => ['p' => 'foo', 'br' => 'empty']]));
        static::assertSame("<div>\n  <a><p>foo</p><br></a>\n</div>", HTML::html(['div' => ['a' => ['p' => 'foo', 'br' => 'empty']]]));
        static::assertSame('<div><a><p>foo</p><br></a></div>', HTML::html(['div' => ['a' => ['p' => 'foo', 'br' => 'empty']]], options: ['indent' => false]));
        static::assertThrows(TypeError::class, fn () => HTML::html(1)); // @phpstan-ignore-line
        static::assertSame('<a href="test">foo</a>', HTML::tag('a', ['href' => 'test'], content: 'foo', options: ['empty' => false]));
        static::assertSame('<br>', HTML::tag('br', attrs: null, content: null, options: ['empty' => true]));
    }

    public function testSanitize()
    {
        static::bootKernel();
        foreach ([
            '<p>a <b>b</b><br><span class="x" onclick="alert(1)">c</span></p>'                  => '<p>a <b>b</b><br /><span>c</span></p>',
            '<a href="https://example.org/?a=b" title="t" rel="me" onclick="x()">한글</a>'       => '<a href="https://example.org/?a&#61;b" title="t">한글</a>',
            '<a href="https://example.org/한글">a</a>'                                           => '<a href="https://example.org/한글">a</a>',
            '<a href="javascript:alert(1)">a</a>'                                               => '<a>a</a>',
            '<a href="/settings">a</a>'                                                         => '<a>a</a>',
            'a<script>alert(1)</script><style>b{}</style><iframe src="https://a.b">c</iframe>d' => 'ad',
            '<img src="x" onerror="alert(1)">a<form action="/x"><input name="a"></form>'        => 'a',
            '<table><tr><td>a</td><td><mark>b</mark></td></tr></table>'                         => 'ab',
            '<ul><li>a</li></ul><pre><code>b</code></pre>'                                      => '<ul><li>a</li></ul><pre><code>b</code></pre>',
            '1 < 2 & 3'                                                                         => '1 &lt; 2 &amp; 3',
            "\xff"                                                                              => '',
        ] as $html => $expected) {
            static::assertSame($expected, HTML::sanitize($html));
        }
    }
}
