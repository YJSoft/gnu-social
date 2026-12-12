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

namespace App\Test\Core;

use App\Core\DB;
use App\Entity\Note;
use App\Core\Router;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use ReflectionClass;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Routing\Route as SRoute;

class RouterTest extends GNUsocialTestCase
{
    public function testRouter()
    {
        parent::bootKernel();
        $rl = new Router();
        $rl->load('', null); // parameters ignored

        $rl->connect(id: 'test_route', uri_path: '/test/{id<\d+>}', target: []);

        $refl = (new ReflectionClass($rl))->getProperty('rc');
        $refl->setAccessible(true);
        $routes = $refl->getValue($rl)->all();
        static::assertIsArray($routes);

        static::assertInstanceOf(SRoute::class, $routes['test_route']);
        static::assertSame('/test/{id}', $routes['test_route']->getPath());
    }

    /**
     * The URLs the queue worker generates are sent to other servers, and Symfony resets the host after each message
     */
    public function testURLsInQueueWorker()
    {
        parent::bootKernel();
        $old     = Common::config('site', 'server');
        $context = Router::$router->getContext();
        Common::setConfig('site', 'server', 'social.example.org', transient: true);
        try {
            for ($i = 0; $i < 2; ++$i) {
                self::bootKernel()->getContainer()->get('event_dispatcher')->dispatch(new WorkerMessageReceivedEvent(new Envelope(new stdClass()), 'low'));
                static::assertSame('https://social.example.org/feed/public', Router::url('feed_public', type: Router::ABSOLUTE_URL));
                $context->setHost('localhost')->setScheme('http');
            }
        } finally {
            Common::setConfig('site', 'server', $old, transient: true);
        }
    }

    public function testURLGen()
    {
        parent::bootKernel();
        $note = DB::findBy(Note::class, [], limit: 1)[0];
        static::assertSame(
            expected: "/object/note/{$note->getUuid()}/attachment/42/thumbnail/big",
            actual: Router::url('note_attachment_thumbnail', [
                'note_id'       => $note->getId(),
                'attachment_id' => 42,
                'size'          => 'big',
            ]),
        );
    }
}
