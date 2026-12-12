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

namespace Component\Circle\Controller;

use function App\Core\I18n\_m;
use App\Core\DB;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Component\Circle\Entity\ActorCircle;
use Component\Collection\Util\Controller\CircleController;

class Circle extends CircleController
{
    /**
     * Render an existing ActorCircle with the given id as a Collection of Actors
     *
     * @param ActorCircle|int $circle_id the desired ActorCircle id
     *
     * @throws \App\Util\Exception\ServerException
     * @throws ClientException
     *
     * @return ControllerResultType
     */
    public function circleById(int|ActorCircle $circle_id): array
    {
        $circle = \is_int($circle_id) ? self::find(['id' => $circle_id]) : $circle_id;
        return [
            '_template'        => 'collection/actors.html.twig',
            'title'            => $circle->getDescription() ?: _m('Circle: {tag}', ['{tag}' => $circle->getTag()]),
            'empty_message'    => _m('No members.'),
            'sort_form_fields' => [],
            'page'             => $this->int('page') ?? 1,
            'actors'           => $circle->getTaggedActors(),
        ];
    }

    /**
     * Get a circle that the current user can see
     *
     * @param array<string, int|string> $criteria
     *
     * @throws ClientException
     */
    public static function find(array $criteria): ActorCircle
    {
        $circle = DB::findOneBy(ActorCircle::class, $criteria, return_null: true);
        if (\is_null($circle) || !$circle->isVisibleTo(Common::actor())) {
            throw new ClientException(_m('No such circle.'), 404);
        }
        return $circle;
    }

    /**
     * @throws ClientException
     */
    public static function findByNickname(string $nickname, string $tag): ActorCircle
    {
        $tagger = LocalUser::getByNickname($nickname) ?? throw new ClientException(_m('No such user.'), 404);
        return self::find(['tagger' => $tagger->getId(), 'tag' => $tag]);
    }

    /**
     * @return ControllerResultType
     */
    public function circleByTaggerIdAndTag(int $tagger_id, string $tag): array
    {
        return $this->circleById(self::find(['tagger' => $tagger_id, 'tag' => $tag]));
    }

    /**
     * @return ControllerResultType
     */
    public function circleByTaggerNicknameAndTag(string $nickname, string $tag): array
    {
        return $this->circleById(self::findByNickname($nickname, $tag));
    }
}
