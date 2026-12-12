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

namespace Plugin\ActivityPub\Util;

use App\Core\ActorLocalRoles;
use App\Core\Router;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;

use App\Core\DB;
use App\Core\HTTPClient;
use App\Core\Log;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\NoSuchActorException;
use App\Util\Exception\NotFoundException;
use Exception;
use InvalidArgumentException;
use const JSON_UNESCAPED_SLASHES;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * ActivityPub's own Explorer
 *
 * Allows to discovery new remote actors
 *
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Explorer
{
    private array $discovered_actors = [];

    /**
     * Shortcut function to get a single profile from its URL.
     *
     * @param bool  $try_online   whether to try online grabbing, defaults to true
     * @param Actor $on_behalf_of AP Actor on behalf of whom any remote lookups are to be performed, defaults to null.
     *                            If null, outgoing GET request(s) will not be http signed.
     * 
     * @throws ClientExceptionInterface
     * @throws NoSuchActorException
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    public static function getOneFromUri(string $uri, bool $try_online = true, ?Actor $on_behalf_of = null): Actor
    {
        $actors = (new self())->lookup($uri, $try_online, $on_behalf_of);
        switch (\count($actors)) {
            case 1:
                return $actors[0];
            case 0:
                throw new NoSuchActorException('Invalid Actor.');
            default:
                throw new InvalidArgumentException('More than one actor found for this URI.');
        }
    }

    /**
     * Get every profile from the given URL
     * This function cleans the $this->discovered_actor_profiles array
     * so that there is no erroneous data
     *
     * @param string $uri          User's url
     * @param bool   $try_online   whether to try online grabbing, defaults to true
     * @param Actor  $on_behalf_of AP Actor on behalf of whom the lookup is being performed, defaults to null.
     *                             If null, outgoing GET request(s) will not be http signed.
     *
     * @throws ClientExceptionInterface
     * @throws NoSuchActorException
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     *
     * @return array of Actor objects
     */
    public function lookup(string $uri, bool $try_online = true, ?Actor $on_behalf_of = null): array
    {
        if (\in_array($uri, ActivityPub::PUBLIC_TO)) {
            return [];
        }

        Log::debug('ActivityPub Explorer: Started now looking for ' . $uri);
        $this->discovered_actors = [];

        return $this->_lookup($uri, $try_online, $on_behalf_of);
    }

    /**
     * Get every profile from the given URL
     * This is a recursive function that will accumulate the results on
     * $discovered_actor_profiles array
     *
     * @param string $uri          User's url
     * @param bool   $try_online   whether to try online grabbing, defaults to true
     * @param Actor  $on_behalf_of Actor on behalf of whom the lookup is being performed, defaults to null.
     *                             If null, outgoing GET request(s) will not be http signed.
     *
     * @throws ClientExceptionInterface
     * @throws NoSuchActorException
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     *
     * @return array of Actor objects
     */
    private function _lookup(string $uri, bool $try_online = true, ?Actor $on_behalf_of = null): array
    {
        $grab_known = $this->grabKnownActor($uri);

        // First check if we already have it locally and, if so, return it.
        // If the known fetch fails and remote grab is required: store locally and return.
        if (!$grab_known && (!$try_online || !$this->grabRemoteActor($uri, $on_behalf_of))) {
            throw new NoSuchActorException('Actor not found.');
        }

        return $this->discovered_actors;
    }

    /**
     * Get a known user profile from its URL and joins it on
     * $this->discovered_actor_profiles
     *
     * @param string $uri Actor's uri
     *
     * @throws Exception
     * @throws NoSuchActorException
     *
     * @return bool success state
     */
    private function grabKnownActor(string $uri): bool
    {
        Log::debug('ActivityPub Explorer: Searching locally for ' . $uri . ' offline.');

        if (!Common::isValidHttpUrl($uri)) {
            Log::debug('ActivityPub Explorer: URI ' . $uri . ' was not a valid http url.');
            return false;
        }

        // Check if uri corresponds to local actor
        $resource_parts = parse_url($uri);
        if ($resource_parts['host'] === Common::config('site', 'server')) {
            $actor = $this::getLocalActorForPath($resource_parts['path'] ?? '/');
            if (!\is_null($actor)) {
                Log::debug('ActivityPub Explorer: Found local ActivityPub Actor for ' . $uri);
                $this->discovered_actors[] = $actor;
                return true;
            } else {
                Log::debug('ActivityPub Explorer: Unable to find a known local ActivityPub Actor for ' . $uri);
            }
        }

        // URI isn't for a local actor, try to get by URI more generally
        $aprofile = DB::findOneBy(ActivitypubActor::class, ['uri' => $uri], return_null: true);
        if (!\is_null($aprofile)) {
            Log::debug('ActivityPub Explorer: Found a known ActivityPub Actor for ' . $uri);
            $this->discovered_actors[] = $aprofile->getActor();
            return true;
        } else {
            Log::debug('ActivityPub Explorer: Unable to find a known ActivityPub Actor for ' . $uri);
        }

        return false;
    }

    /**
     * Get a remote user(s) profile(s) from its URL and joins it on
     * $this->discovered_actor_profiles
     *
     * @param string $uri          User's url
     * @param Actor  $on_behalf_of Actor on behalf of whom http GET requests are to be made, defaults to null.
     *                             If null, outgoing GET request(s) will not be http signed.
     *
     * @throws ClientExceptionInterface
     * @throws NoSuchActorException
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     *
     * @return bool success state
     */
    private function grabRemoteActor(string $uri, ?Actor $on_behalf_of = null): bool
    {
        $response = $this->get($uri, $on_behalf_of);
        $res      = json_decode($response->getContent(), true);
        if ($response->getStatusCode() == 410) { // If it was deleted
            return true; // Nothing to add.
        } elseif (!HTTPClient::statusCodeIsOkay($response)) { // If it is unavailable
            return false; // Try to add at another time.
        }
        if (\is_null($res)) {
            Log::debug('ActivityPub Explorer: Invalid response returned from given Actor URL: ' . $res);
            return true; // Nothing to add.
        }

        // The document must be the one of the actor it claims to be, otherwise get it from the claimed id
        if (($res['type'] ?? null) !== 'OrderedCollection' && ($id = $res['id'] ?? null) !== $uri) {
            if (!\is_string($id) || !Common::isValidHttpUrl($id) || ActivityPub::sameAuthority($id, Common::config('site', 'url') ?? 'https://' . Common::config('site', 'server'))) {
                return false;
            }
            if ($this->grabKnownActor($id)) {
                return true;
            }
            $response = $this->get($id, $on_behalf_of);
            if (!HTTPClient::statusCodeIsOkay($response)) {
                return false;
            }
            $res = json_decode($response->getContent(), true);
            if (($res['id'] ?? null) !== $id) {
                return false;
            }
        }

        if ($res['type'] === 'OrderedCollection') { // It's a potential collection of actors!!!
            Log::debug('ActivityPub Explorer: Found a collection of actors for ' . $uri);
            // The items might not be public, that's not an error
            if (\is_string($res['first'] ?? null)) {
                $this->travelCollection($res['first'], $on_behalf_of);
            }
            return true;
        } else {
            try {
                $this->discovered_actors[] = DB::wrapInTransaction(fn () => Model\Actor::fromJson(json_encode($res)))->getActor();
                return true;
            } catch (Exception $e) {
                Log::debug(
                    'ActivityPub Explorer: Invalid potential remote actor while grabbing remotely: ' . $uri
                    . '. He returned the following: ' . json_encode($res, JSON_UNESCAPED_SLASHES)
                    . ' and the following exception: ' . $e->getMessage(),
                );
                return false;
            }
        }

        return false;
    }

    /**
     * Allows the Explorer to transverse a collection of persons.
     *
     * @param Actor  $on_behalf_of Actor on behalf of whom http GET requests are to be made, defaults to null.
     *                             If null, outgoing GET request(s) will not be http signed.
     * @param string $uri          Collection's url
     *
     * @throws ClientExceptionInterface
     * @throws NoSuchActorException
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    private function travelCollection(string $uri, ?Actor $on_behalf_of = null, int $max_pages = 10): bool
    {
        $response = $this->get($uri, $on_behalf_of);
        $res      = json_decode($response->getContent(), true);

        if (!isset($res['orderedItems'])) {
            return false;
        }

        // Accumulate findings
        foreach ($res['orderedItems'] as $actor_uri) {
            $this->_lookup($actor_uri, true, $on_behalf_of);
        }

        // Go through entire collection
        if (\is_string($res['next'] ?? null) && $max_pages > 1) {
            $this->travelCollection($res['next'], $on_behalf_of, $max_pages - 1);
        }

        return true;
    }

    /**
     * Perform an http GET request to the given uri. Will be http-signed on behalf of given Actor, if provided.
     *
     * @param Actor  $on_behalf_of Actor on behalf of whom http GET requests are to be made, defaults to null.
     *                             If null, outgoing GET request(s) will not be http signed.
     * @param string $uri          uri of remote resource, expected to return an Activity/Object of some kind.
     * 
     * @return ResponseInterface The http response, for further processing.
     */
    public static function get(string $uri, ?Actor $on_behalf_of = null): ResponseInterface
    {
        if (!\is_null($on_behalf_of)) {
            // sign the http GET request
            return self::signedGet($uri, $on_behalf_of);
        }

        // just do a bare request
        $response = HTTPClient::get($uri, ['headers' => ActivityPub::HTTP_CLIENT_HEADERS]);
        // Some servers only answer to those who identify themselves
        if (\in_array($response->getStatusCode(), [401, 403]) && !\is_null($actor = self::getDefaultSigner())) {
            return self::signedGet($uri, $actor);
        }
        return $response;
    }

    /**
     * Servers with what Mastodon calls authorized fetch or secure mode only answer to signed requests.
     * The signature includes the host and path, so each redirect has to be signed again
     */
    private static function signedGet(string $uri, Actor $actor, int $max_redirects = 5): ResponseInterface
    {
        while (true) {
            $response = HTTPClient::get($uri, [
                'headers'       => HTTPSignature::sign($actor, $uri, body: false, addlHeaders: [], method: 'get'),
                'max_redirects' => 0,
                'timeout'       => 20, // The other server fetches our key before answering
            ]);
            $next = \in_array($response->getStatusCode(), [301, 302, 303, 307, 308]) ? $response->getInfo('redirect_url') : null;
            if (!\is_string($next) || !Common::isValidHttpUrl($next) || --$max_redirects < 0) {
                return $response;
            }
            $uri = $next;
        }
    }

    /**
     * Who to sign requests with when they're not on behalf of someone in particular: who's
     * logged in or, for things done in the background, the first operator of this instance
     */
    private static function getDefaultSigner(): ?Actor
    {
        return Common::actor() ?? DB::dql(
            'SELECT a FROM actor a WHERE a.is_local = true AND a.type = :type AND BIT_AND(a.roles, :operator) > 0 ORDER BY a.id ASC',
            ['type' => Actor::PERSON, 'operator' => ActorLocalRoles::OPERATOR],
            ['limit' => 1],
        );
    }

    /**
     * Get a remote user array from its URL (this function is only used for
     * profile updating and shall not be used for anything else)
     *
     * @param string $uri          User's url
     * @param Actor  $on_behalf_of Actor on behalf of whom http GET requests are to be made, defaults to null.
     *                             If null, outgoing GET request(s) will not be http signed.
     *
     * @throws ClientExceptionInterface
     * @throws Exception
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     *
     * @return null|string If it is able to fetch, false if it's gone
     *                     // Exceptions when network issues or unsupported Activity format
     */
    public static function getRemoteActorActivity(string $uri, ?Actor $on_behalf_of = null): string|null
    {
        $response = Explorer::get($uri, $on_behalf_of);
        // If it was deleted
        if ($response->getStatusCode() == 410) {
            return null;
        } elseif (!HTTPClient::statusCodeIsOkay($response)) { // If it is unavailable
            throw new Exception('Non Ok Status Code for given Actor URL.');
        }
        return $response->getContent();
    }

    /**
     * Parse the given path and return the actor it corresponds to.
     *
     * @param string $path Path on *this instance*. Something like `/actor/1` or `/object/note/1`
     *
     * @return Actor|null The actor corresponding to/owning the given uri, null if not found.
     */
    public static function getLocalActorForPath(string $path): Actor|null
    {
        if (!\is_null($actor = Actor::getByLocalPath($path))) {
            return $actor;
        }
        try {
            $match = Router::match($path);
            return $match['_route'] === 'note_view' ? Note::getById(Note::idFromPublic($match['note_id']))->getActor() : null;
        } catch (RoutingException|NotFoundException) {
            return null;
        }
    }
}
