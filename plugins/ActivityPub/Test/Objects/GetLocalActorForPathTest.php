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

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\DB;
use App\Core\Router;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\GNUsocialTestCase;
use Plugin\ActivityPub\Util\Explorer;

class GetLocalActorForPathTest extends GNUsocialTestCase
{
    public function testPersonFromURI1()
    {
        self::bootKernel();
        $expected_person = DB::findOneBy(LocalUser::class, ['nickname' => 'some_user'])->getActor();
        $path = parse_url($expected_person->getUri(), \PHP_URL_PATH);
        $person = Explorer::getLocalActorForPath($path);
        static::assertNotNull($person);
    }

    public function testPersonFromURL1()
    {
        self::bootKernel();
        $expected_person = DB::findOneBy(LocalUser::class, ['nickname' => 'some_user'])->getActor();
        $path = parse_url($expected_person->getUri(), \PHP_URL_PATH);
        $person = Explorer::getLocalActorForPath($path);
        static::assertNotNull($person);
    }

    public function testPersonFromURI2()
    {
        self::bootKernel();
        $expected_person = DB::findOneBy(LocalUser::class, ['nickname' => 'admin'])->getActor();
        $path = parse_url($expected_person->getUri(), \PHP_URL_PATH);
        $person = Explorer::getLocalActorForPath($path);
        static::assertNotNull($person);
    }

    public function testPersonFromURL2()
    {
        self::bootKernel();
        $expected_person = DB::findOneBy(LocalUser::class, ['nickname' => 'admin'])->getActor();
        $path = parse_url($expected_person->getUri(), \PHP_URL_PATH);
        $person = Explorer::getLocalActorForPath($path);
        static::assertNotNull($person);
    }

    public function testPersonFromNoteURL()
    {
        self::bootKernel();
        $expected_person = DB::findOneBy(LocalUser::class, ['nickname' => 'taken_user'])->getActor();
        $note = DB::findBy(Note::class, ['actor_id' => $expected_person->getId(), 'content' => 'some other content'], limit: 1)[0];
        $note_url = Router::url('note_view', ['id' => $note->getId()], Router::ABSOLUTE_URL);
        $path = parse_url($note_url, \PHP_URL_PATH);
        $person = Explorer::getLocalActorForPath($path);
        static::assertNotNull($person);
    }
}
