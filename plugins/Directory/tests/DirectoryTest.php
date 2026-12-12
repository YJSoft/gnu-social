<?php

declare(strict_types = 1);

namespace Plugin\Directory\tests;

use App\Util\Common;
use App\Util\GNUsocialTestCase;
use Plugin\Directory\Controller\Directory;

class DirectoryTest extends GNUsocialTestCase
{
    public function testOrder()
    {
        $client = static::createClient();
        foreach (Directory::ALLOWED_FIELDS as $field) {
            foreach (['ASC', 'DESC'] as $op) {
                $client->request('GET', "/directory/people?order_by={$field}&order_op={$op}");
                $this->assertResponseIsSuccessful("{$field} {$op}");
            }
        }
        $client->request('GET', '/directory/people?order_by=password');
        $this->assertResponseStatusCodeSame(400);
    }

    public function testPagination()
    {
        $client = static::createClient();
        $old    = Common::config('feeds', 'entries_per_page');
        Common::setConfig('feeds', 'entries_per_page', 1, transient: true);
        try {
            $crawler = $client->request('GET', '/directory/people?order_by=created');
            static::assertCount(0, $crawler->filter('a[rel=prev]'));
            $next = $crawler->filter('a[rel=next]')->attr('href');
            static::assertStringContainsString('order_by=created', $next);
            $crawler = $client->request('GET', $next);
            $this->assertResponseIsSuccessful();
            static::assertCount(1, $crawler->filter('a[rel=prev]'));
        } finally {
            Common::setConfig('feeds', 'entries_per_page', $old, transient: true);
        }
    }
}
