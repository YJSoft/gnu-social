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

/**
 * ActivityPub implementation for GNU social
 *
 * @package   GNUsocial
 * @category  ActivityPub
 *
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @copyright 2018-2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\ActivityPub\Controller;

use ActivityPhp\Type\AbstractObject;
use App\Core\Controller;
use App\Core\DB;
use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Queue;
use App\Core\Router;
use App\Entity\Actor;
use App\Util\Common;
use App\Util\Exception\ClientException;
use Exception;
use InvalidArgumentException;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\IncomingSignature;
use Plugin\ActivityPub\Util\Model;
use Plugin\ActivityPub\Util\TypeResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * ActivityPub Inbox Handler
 *
 * @copyright 2018-2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Inbox extends Controller
{
    public function onGet(Request $request, ?int $actor_id = null): TypeResponse
    {
        return new TypeResponse(json_encode(['error' => 'No AP C2S inbox yet.']), 400);
    }

    /**
     * The inbox of one of our actors. As Controller::handle doesn't pass route parameters on, and
     * the signature includes the path, we have to
     */
    public function actorInbox(Request $request, int $actor_id): TypeResponse
    {
        return $request->isMethod('POST') ? $this->onPost($request, $actor_id) : $this->onGet($request, $actor_id);
    }

    /**
     * Create an Inbox Handler to receive something from someone.
     */
    public function onPost(Request $request, ?int $actor_id = null): TypeResponse
    {
        $error = function (string $m, ?Exception $e = null, int $status = 400): TypeResponse {
            Log::error("ActivityPub Error Answer: {$m}", ['exception' => $e]);
            return new TypeResponse(json_encode(['error' => $m]), $status);
        };
        // What was signed includes where it was sent to
        $url = Router::url('activitypub_inbox', type: Router::ABSOLUTE_URL);

        if (!\is_null($actor_id)) {
            try {
                $owner = DB::findOneBy(Actor::class, ['id' => $actor_id, 'is_local' => true]); // Either a person or a group
                $url   = Router::url('activitypub_actor_inbox', ['actor_id' => $owner->getId()], type: Router::ABSOLUTE_URL);
            } catch (Exception $e) {
                throw new ClientException(_m('No such actor.'), 404, previous: $e);
            }
        }

        Log::debug('ActivityPub Inbox: Received a POST request.');
        $body = (string) $request->getContent();
        Log::debug('ActivityPub Inbox: Request Body content: ' . $body);
        try {
            $signature = IncomingSignature::fromRequest($request, $url);
        } catch (InvalidArgumentException $e) {
            // Unlike with 400, servers try again later, and those that support more than one kind of signature try another
            return $error($e->getMessage(), $e, 401);
        }
        try {
            $type = Model::jsonToType($body);
        } catch (Exception $e) {
            return $error('Invalid activity.', $e);
        }

        $actor_uri = $type->get('actor');
        $actor_uri = $actor_uri instanceof AbstractObject ? $actor_uri->get('id') : $actor_uri;
        if (!\is_string($actor_uri) || !Common::isValidHttpUrl($actor_uri)) {
            return $error('Actor not found in the request.');
        }
        $type->set('actor', $actor_uri);

        // Servers tell everyone when someone leaves. There's nothing to do if we never knew them, and their key is gone
        $object     = $type->get('object');
        $object_uri = $object instanceof AbstractObject ? $object->get('id') : $object;
        if ($type->get('type')                                                                                                                                                                                                                                                                         === 'Delete' && $object_uri === $actor_uri
                                                                                                                                                                                                                                                                                                                    && DB::count(ActivitypubActor::class, ['uri' => $actor_uri]) === 0) {
            return new TypeResponse($type, status: 202);
        }

        $to_actor = $this->deriveActivityTo($type);

        // It may have been passed on by another, such as a relay
        $signer_uri = ActivityPub::sameAuthority($signature->key_id, $actor_uri) ? $actor_uri : explode('#', $signature->key_id)[0];
        try {
            if (ActivityPub::sameAuthority($signer_uri, Router::url('root', type: Router::ABSOLUTE_URL))) {
                throw new Exception('Only remote actors can use this endpoint.');
            }
            $actor    = DB::wrapInTransaction(fn () => Explorer::getOneFromUri($signer_uri, try_online: true, on_behalf_of: $to_actor));
            $ap_actor = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()]);
        } catch (Exception $e) {
            return $error('Invalid actor.', $e);
        }

        $activitypub_rsa = ActivitypubRsa::getByActor($actor);
        $verified        = $signature->isFrom($activitypub_rsa->getPublicKey());

        // If the signature fails verification the first time, update profile as it might have changed public key
        if (!$verified) {
            try {
                $res = Explorer::getRemoteActorActivity($ap_actor->getUri(), $to_actor);
                if (\is_null($res)) {
                    return $error('Invalid remote actor (null response).');
                }
                if ((json_decode($res, true)['id'] ?? null) !== $ap_actor->getUri()) {
                    return $error('Invalid remote actor (id mismatch).');
                }
            } catch (Exception $e) {
                return $error('Invalid remote actor.', $e);
            }
            try {
                ActivitypubActor::update_profile($ap_actor, $actor, $activitypub_rsa, $res);
            } catch (Exception $e) {
                return $error('Failed to update remote actor information.', $e);
            }
            $verified = $signature->isFrom($activitypub_rsa->getPublicKey()); // it may have been rotated
        }

        // If it still failed despite profile update
        if (!$verified) {
            Log::debug('ActivityPub Inbox: HTTP Signature: Invalid signature.');
            return $error('Invalid signature.', null, 401);
        }

        if ($actor->isPerson() && !$actor->canParticipate()) {
            return $error('This actor has not been approved to participate.', null, 403);
        }

        Log::debug('ActivityPub Inbox: HTTP Signature: Authorised request. Will now start the inbox handler.');

        Queue::enqueue(
            payload: [$ap_actor, $actor, $type],
            queue: 'ActivitypubInbox',
            priority: false,
        );

        return new TypeResponse($type, status: 202);
    }

    /**
     * Poke at the given AbstractObject to find out who it is 'to'.
     * Function will check through the 'to', 'cc', and 'object' fields
     * of the given type (in that order) to check if if points to anyone
     * on our instance. The first found candidate will be returned.
     *
     * @param AbstractObject $type
     *
     * @throws Exception
     *
     * @return null|Actor The discovered actor, if found. null otherwise.
     */
    private function deriveActivityTo(AbstractObject $type): Actor|null
    {
        foreach (['to', 'cc'] as $field) {
            foreach ((array) $type->get($field) as $uri) {
                if (!\is_string($uri)) {
                    continue;
                }
                $actor = self::uriToMaybeLocalActor($uri);
                if (!\is_null($actor)) {
                    return $actor;
                }
            }
        }

        // if it's not to or cc anyone we have to dive deeper
        if ($type->has('object')) {
            // the 'object' field might just be a uri of one
            // of our Actors, if this is a follow or block
            $object = $type->get('object');
            if (\is_string($object)) {
                $actor = self::uriToMaybeLocalActor($object);
                if (!\is_null($actor)) {
                    return $actor;
                }
            } elseif ($object instanceof AbstractObject) {
                // if the inner object is also a Type, repeat the process
                return $this->deriveActivityTo($object);
            }
        }

        return null;
    }

    /**
     * Get local actor that owns or corresponds to given uri.
     *
     * @param string $uri
     *
     * @return null|Actor
     */
    private static function uriToMaybeLocalActor(string $uri): Actor|null
    {
        $parsed = parse_url($uri);
        // check if this uri belongs to us
        if (($parsed['host'] ?? null) === Common::config('site', 'server')) {
            // it is our uri so we should be able to get
            // the actor without making any remote calls
            $actor = Explorer::getLocalActorForPath($parsed['path'] ?? '/');
            if (!\is_null($actor)) {
                return $actor;
            }
        }
        return null;
    }
}
