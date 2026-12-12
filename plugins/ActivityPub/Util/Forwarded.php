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

namespace Plugin\ActivityPub\Util;

use ActivityPhp\Type\AbstractObject;
use App\Core\DB;
use App\Core\HTTPClient;
use App\Core\Log;
use App\Entity\Note;
use Exception;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubRelay;

/**
 * Activities that we get from someone other than who made them: a relay, or a server that passes on the replies to its notes
 *
 * As they're not from who sends them, they only tell us what to ask its origin for
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Forwarded
{
    /**
     * @throws Exception if it has to be tried again
     */
    public static function handle(ActivitypubActor $sender, AbstractObject $activity): void
    {
        $object   = $activity->get('object');
        $uri      = Model\Note::uris($object)[0] ?? null;
        $is_relay = ActivitypubRelay::isRelay($sender);
        if (\is_null($uri)) {
            return;
        }
        $known = ActivityPub::findKnown($uri);
        switch ($activity->get('type')) {
            case 'Create':
                $parent_uri = $object instanceof AbstractObject ? Model\Note::uris($object->get('inReplyTo'))[0] ?? null : null;
                // Others can only tell us about the conversations that we have
                if (\is_null($known) && ($is_relay || (!\is_null($parent_uri) && ActivityPub::findKnown($parent_uri) instanceof Note))) {
                    self::import($uri);
                }
                break;
            case 'Announce':
                if (\is_null($known) && $is_relay) {
                    self::import($uri);
                }
                break;
            case 'Update':
                if ($known instanceof Note && !$known->getIsLocal()) {
                    $response = Explorer::get($uri);
                    if (HTTPClient::statusCodeIsOkay($response)) {
                        Model\Note::update($known, Model::jsonToType($response->getContent()));
                    }
                }
                break;
            case 'Delete':
                if ($known instanceof Note && !$known->getIsLocal() && $known->getActor()->getUri() === $activity->get('actor') && self::isGone($uri)) {
                    Model\Activity::fromJson($activity, ['source' => 'ActivityPub']);
                    DB::flush();
                }
                break;
            default:
                Log::debug("ActivityPub: nothing to do with a forwarded {$activity->get('type')}.");
        }
    }

    /**
     * Get a public note from its origin, if we don't have it yet
     */
    public static function import(string $uri): void
    {
        $object = ActivityPub::getObjectByUri($uri);
        if ($object instanceof AbstractObject && \in_array($object->get('type'), ['Create', 'Announce'])) {
            $inner  = Model\Note::uris($object->get('object'))[0] ?? null;
            $object = \is_null($inner) ? null : ActivityPub::getObjectByUri($inner);
        }
        if (!$object instanceof AbstractObject || !\in_array($object->get('type'), Model\Note::SUPPORTED_TYPES)) {
            return;
        }
        $audience = [...Model\Note::uris($object->get('to')), ...Model\Note::uris($object->get('cc'))];
        if (array_intersect(ActivityPub::PUBLIC_TO, $audience) === []) {
            return;
        }
        DB::wrapInTransaction(fn () => Model\Note::fromJson($object));
    }

    private static function isGone(string $uri): bool
    {
        $response = Explorer::get($uri);
        return \in_array($response->getStatusCode(), [404, 410])
            || (json_decode($response->getContent(throw: false), true)['type'] ?? null) === 'Tombstone';
    }
}
