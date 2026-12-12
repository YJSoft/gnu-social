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

namespace App\Test\Core\DB;

use App\Core\DB;
use App\Core\DB\UpdateListener;
use App\Entity\Actor;
use App\Util\GNUsocialTestCase;
use DateTime;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use ReflectionClass;

class UpdateListenerTest extends GNUsocialTestCase
{
    public function testPreUpdateExists()
    {
        static::bootKernel();
        $actor = DB::findOneBy(Actor::class, ['nickname' => 'taken_user']);
        $date  = new DateTime('1999-09-23');
        $actor->setModified($date);
        static::assertSame($actor->getModified(), $date);

        $em = (new ReflectionClass(DB::class))->getStaticPropertyValue('em'); // The one that's managing the entity
        $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata(Actor::class), $actor);
        $change_set = [];
        $args       = new PreUpdateEventArgs($actor, $em, $change_set);
        $ul         = new UpdateListener();
        $ul->preUpdate($args);

        static::assertNotSame($actor->getModified(), $date);
    }

    public function testPreUpdateDoesNotExist()
    {
        static::bootKernel();
        $attention = DB::dql('SELECT att FROM Component\Notification\Entity\Attention att JOIN local_group lg WITH att.target_id = lg.actor_id WHERE lg.nickname = :nickname', ['nickname' => 'taken_public_group'])[0];
        static::assertTrue(!method_exists($attention, 'setModified'));

        $em = (new ReflectionClass(DB::class))->getStaticPropertyValue('em'); // The one that's managing the entity
        $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata(\Component\Notification\Entity\Attention::class), $attention);
        $change_set = [];
        $args       = new PreUpdateEventArgs($attention, $em, $change_set);
        $ul         = new UpdateListener();
        $ul->preUpdate($args);
        static::assertSame([], $em->getUnitOfWork()->getEntityChangeSet($attention));
    }
}
