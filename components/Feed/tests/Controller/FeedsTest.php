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

namespace Component\Feed\tests\Controller;

use App\Core\DB;
use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Test\AssertThrows;
use App\Util\GNUsocialTestCase;
use Component\Feed\Controller\Feeds;
use Component\Posting\Posting;

class FeedsTest extends GNUsocialTestCase
{
    use AssertThrows;

    public function testPublic()
    {
        // This calls static::bootKernel(), and creates a "client" that is acting as the browser
        $client  = static::createClient();
        $crawler = $client->request('GET', Router::url('feed_public'));
        $this->assertResponseIsSuccessful();
    }

    public function testHome()
    {
        // This calls static::bootKernel(), and creates a "client" that is acting as the browser
        $client  = static::createClient();
        $crawler = $client->request('GET', Router::url('feed_home'));
        $this->assertResponseStatusCodeSame(302);
    }

    /**
     * Feeds only have the notes that those who are looking can see
     */
    public function testScope()
    {
        $client = static::createClient();
        $author = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $target = DB::findOneBy(Actor::class, ['nickname' => 'taken_user', 'is_local' => true]);
        foreach ([VisibilityScope::EVERYWHERE, VisibilityScope::LOCAL, VisibilityScope::MESSAGE] as $scope) {
            Posting::storeLocalNote(
                $author,
                "scopetest {$scope->name}",
                'text/plain',
                locale: 'en',
                scope: $scope,
                attentions: [$target],
            );
        }
        $seen = function (string $route) use ($client): array {
            $client->request('GET', Router::url($route));
            preg_match_all('/scopetest ([A-Z]+)/', $client->getResponse()->getContent(), $matches);
            $scopes = array_values(array_unique($matches[1]));
            sort($scopes);
            return $scopes;
        };
        static::assertSame(['EVERYWHERE', 'LOCAL'], $seen('feed_public')); // Local means it isn't federated, not that it's private
        try {
            $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'private_group_user'], return_null: true) ?? DB::findBy(LocalUser::class, ['not_in' => ['id' => [$author->getId(), $target->getId()]]], limit: 1)[0]);
            static::assertNotContains('MESSAGE', $seen('feed_public'));
            $client->loginUser(DB::findOneBy(LocalUser::class, ['id' => $target->getId()]));
            static::assertContains('MESSAGE', $seen('feed_notifications'));
        } finally {
            static::bootKernel()->getContainer()->get('test.service_container')->get('security.token_storage')->setToken(null);
            $client->getCookieJar()->clear();
        }
    }
}
