<?php

declare(strict_types = 1);

namespace Plugin\StoreRemoteMedia\tests;

use PHPUnit\Framework\TestCase;
use Plugin\StoreRemoteMedia\StoreRemoteMedia;

class StoreRemoteMediaTest extends TestCase
{
    public function testGetTitle()
    {
        $url = 'https://example.org/files/a%20cat.png?size=1';
        foreach ([
            'a cat.png' => [null, 'inline', 'attachment; filename=""'],
            'dog.png'   => ['attachment; filename=dog.png', 'attachment; filename="dog.png"; size=1', 'inline; FileName = "/etc/dog.png"', 'attachment; filename="..\\\\dog.png"'],
            '개.png'     => ["attachment; filename=\"x.png\"; filename*=UTF-8''%EA%B0%9C.png", "attachment; filename*=UTF-8'ko'%EA%B0%9C.png"],
            'a "b".png' => ['attachment; filename="a \"b\".png"'],
        ] as $title => $dispositions) {
            foreach ($dispositions as $disposition) {
                static::assertSame($title, StoreRemoteMedia::getTitle($url, \is_null($disposition) ? [] : ['content-disposition' => [$disposition]]), (string) $disposition);
            }
        }
        static::assertNull(StoreRemoteMedia::getTitle('https://example.org', []));
        static::assertNull(StoreRemoteMedia::getTitle('https://example.org/', []));
    }
}
