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
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\ActivityPub\Util\Model;

use ActivityPhp\Type\AbstractObject;
use App\Core\ActorLocalRoles;
use App\Core\DB;
use App\Core\Event;
use App\Core\GSFile;
use App\Core\HTTPClient;
use App\Core\Log;
use App\Core\Router;
use App\Util\Common;
use App\Entity\Actor as GSActor;
use App\Util\Exception\ServerException;
use App\Util\TemporaryFile;
use Component\Avatar\Avatar;
use Component\Group\Entity\LocalGroup;
use DateTime;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Plugin\ActivityPub\Util\Model;

/**
 * This class handles translation between JSON and GSActors
 *
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Actor extends Model
{
    public static array $_gs_actor_type_to_as2_actor_type = [
        GSActor::PERSON => 'Person',
        GSActor::GROUP  => 'Group',
        GSActor::BOT    => 'Application',
    ];
    public static array $_as2_actor_type_to_gs_actor_type = [
        'Person'       => GSActor::PERSON,
        'Group'        => GSActor::GROUP,
        'Organization' => GSActor::GROUP,
        'Application'  => GSActor::BOT,
        'Service'      => GSActor::BOT,
    ];

    /**
     * Create an Entity from an ActivityStreams 2.0 JSON string
     * This will persist a new GSActor, ActivityPubRSA, and ActivityPubActor
     *
     * @throws \Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface
     * @throws \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface
     */
    public static function fromJson(string|AbstractObject $json, array $options = []): ActivitypubActor
    {
        $object = \is_string($json) ? self::jsonToType($json) : $json;

        switch ($object->get('type')) {
            case 'Application':
            case 'Service':
            case 'Person':
                $roles = ActorLocalRoles::VISITOR; // Can view and send direct messages
                // Keep what the operator decided for actors we already knew
                if (isset($options['objects']['Actor']) ? $options['objects']['Actor']->canParticipate() : Common::config('new_users', 'remote_can_participate')) {
                    $roles |= ActorLocalRoles::PARTICIPANT;
                }
                break;
            case 'Group':
            case 'Organization':
                $roles = ActorLocalRoles::VISITOR; // Can send direct messages to other actors
                if ($object->get('private')) {
                    $roles |= ActorLocalRoles::PRIVATE_GROUP;
                }
                break;
            default:
                $roles = ActorLocalRoles::NONE;
        }

        // These might be decoded as either an array or an object, depending on whether they have a type
        $inner = function (string $prop, string $key) use ($object): ?string {
            $value = $object->has($prop) ? $object->get($prop) : null;
            if ($value instanceof AbstractObject) {
                $value = $value->has($key) ? $value->get($key) : null;
            } else {
                $value = \is_array($value) ? ($value[$key] ?? null) : null;
            }
            return \is_string($value) ? $value : null;
        };

        // Actor
        $actor_map = [
            'nickname' => $object->get('preferredUsername'),
            'fullname' => !empty($object->get('name')) ? $object->get('name') : null,
            'created'  => new DateTime($object->get('published') ?? 'now'),
            'bio'      => $object->get('summary'),
            'is_local' => false, // duh!
            'type'     => self::$_as2_actor_type_to_gs_actor_type[$object->get('type')],
            'roles'    => $roles,
            'modified' => new DateTime(),
        ];
        if (isset($options['objects']['Actor'])) {
            $actor = GSActor::createOrUpdate($options['objects']['Actor'], $actor_map);
        } else {
            $actor = GSActor::create($actor_map);
            DB::persist($actor);
        }

        // ActivityPub Actor
        $ap_actor_map = [
            'inbox_uri'        => $object->get('inbox'),
            'inbox_shared_uri' => $inner('endpoints', 'sharedInbox'),
            'uri'              => $object->get('id'),
            'actor_id'         => $actor->getId(),
            'url'              => $object->get('url') ?? null,
            'fields'           => self::fields(\is_string($json) ? json_decode($json, true) : $json->toArray()),
        ];
        if (isset($options['objects']['ActivitypubActor'])) {
            $ap_actor = ActivitypubActor::createOrUpdate($options['objects']['ActivitypubActor'], $ap_actor_map);
        } else {
            $ap_actor = ActivitypubActor::create($ap_actor_map);
            DB::persist($ap_actor);
        }

        // Public Key
        $ap_rsa_map = [
            'actor_id'   => $actor->getID(),
            'public_key' => $inner('publicKey', 'publicKeyPem'),
        ];
        if (isset($options['objects']['ActivitypubRsa'])) {
            $apRSA = ActivitypubRsa::createOrUpdate($options['objects']['ActivitypubRsa'], $ap_rsa_map);
        } else {
            $apRSA = ActivitypubRsa::create($ap_rsa_map);
            DB::persist($apRSA);
        }

        // Avatar
        if ($object->has('icon') && !empty($object->get('icon'))) {
            try {
                // Retrieve media
                $icon         = $object->get('icon');
                $icon         = \is_array($icon) ? ($icon[0] ?? $icon) : $icon; // Some servers send a list
                $icon         = $icon instanceof AbstractObject ? $icon->toArray() : (array) $icon;
                $get_response = HTTPClient::get($icon['url'] ?? throw new Exception('It has no URL'));
                $media        = $get_response->getContent();
                $mimetype     = $get_response->getHeaders()['content-type'][0] ?? null;
                unset($get_response);

                // Only handle if it is an image
                if (GSFile::mimetypeMajor($mimetype) === 'image') {
                    // Ignore empty files
                    if (!empty($media)) {
                        // Create an attachment for this
                        $temp_file = new TemporaryFile();
                        $temp_file->write($media);
                        $attachment = GSFile::storeFileAsAttachment($temp_file);
                        // Delete current avatar if there's one
                        if (!\is_null($avatar = DB::findOneBy(\Component\Avatar\Entity\Avatar::class, ['actor_id' => $actor->getId()], return_null: true))) {
                            $avatar->delete();
                        }

                        DB::persist($attachment);
                        DB::persist(\Component\Avatar\Entity\Avatar::create([
                            'actor_id'      => $actor->getId(),
                            'attachment_id' => $attachment->getId(),
                            'title'         => $icon['name'] ?? null,
                        ]));

                        Event::handle('AvatarUpdate', [$actor->getId()]);
                    }
                }
            } catch (Exception $e) {
                // Let the exception go, it isn't a serious issue
                Log::warning('ActivityPub Explorer: An error occurred while grabbing remote avatar: ' . $e->getMessage());
            }
        } else {
            // Delete existing avatar if any
            try {
                $avatar = DB::findOneBy(\Component\Avatar\Entity\Avatar::class, ['actor_id' => $actor->getId()]);
                $avatar->delete();
                Event::handle('AvatarUpdate', [$actor->getId()]);
            } catch (Exception) {
                // No avatar set, so cannot delete
            }
        }

        Event::handle('ActivityPubCreateOrUpdateActor', [$object, &$actor, &$ap_actor]);
        return $ap_actor;
    }

    /**
     * The additional information in the profile, such as links, as text. Other servers may send the values as HTML
     *
     * @param array<string, mixed> $document
     */
    private static function fields(array $document): ?string
    {
        $text   = fn (mixed $html): string => mb_substr(trim(html_entity_decode(strip_tags(\is_string($html) ? $html : ''), \ENT_QUOTES | \ENT_HTML5)), 0, 500);
        $fields = [];
        foreach (\is_array($document['attachment'] ?? null) ? $document['attachment'] : [] as $field) {
            if (!\is_array($field) || ($field['type'] ?? null) !== 'PropertyValue' || ($name = $text($field['name'] ?? '')) === '') {
                continue;
            }
            $new = ['name' => $name, 'value' => $text($field['value'] ?? '')];
            if (preg_match('/<a\s[^>]*href=["\']([^"\']+)["\']/i', \is_string($field['value'] ?? null) ? $field['value'] : '', $match) && Common::isValidHttpUrl($href = html_entity_decode($match[1]))) {
                $new['href'] = $href;
            }
            $fields[] = $new;
            if (\count($fields) === 20) {
                break;
            }
        }
        return $fields === [] ? null : json_encode($fields, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Get a JSON
     *
     * @param null|int $options PHP JSON options
     *
     * @throws ServerException
     */
    public static function toJson(mixed $object, int $options = \JSON_UNESCAPED_SLASHES): string
    {
        if ($object::class !== GSActor::class) {
            throw new InvalidArgumentException('First argument type must be an Actor.');
        }
        $rsa        = ActivitypubRsa::getByActor($object);
        $public_key = $rsa->getPublicKey();
        $uri        = $object->getUri(Router::ABSOLUTE_URL);
        $attr       = [
            '@context'  => ActivityPub::$activity_streams_two_context,
            'type'      => ($object->getType() === GSActor::GROUP) ? (DB::findOneBy(LocalGroup::class, ['actor_id' => $object->getId()], return_null: true)?->getType() === 'organisation' ? 'Organization' : 'Group') : self::$_gs_actor_type_to_as2_actor_type[$object->getType()],
            'id'        => $uri,
            'inbox'     => Router::url('activitypub_actor_inbox', ['actor_id' => $object->getId()], Router::ABSOLUTE_URL),
            'outbox'    => Router::url('activitypub_actor_outbox', ['actor_id' => $object->getId()], Router::ABSOLUTE_URL),
            'following' => Router::url('actor_subscriptions_id', ['actor_id' => $object->getId()], Router::ABSOLUTE_URL),
            'followers' => Router::url('actor_subscribers_id', ['actor_id' => $object->getId()], Router::ABSOLUTE_URL),
            'liked'     => Router::url('favourites_view_by_actor_id', ['actor_id' => $object->getId()], Router::ABSOLUTE_URL),
            //'streams' =>
            'preferredUsername' => $object->getNickname(),
            'publicKey'         => [
                'id'           => $uri . '#public-key',
                'owner'        => $uri,
                'publicKeyPem' => $public_key,
            ],
            'name'      => $object->getFullname(),
            'location'  => $object->getLocation(),
            'published' => $object->getCreated()->format(DateTimeInterface::RFC3339),
            'summary'   => $object->getBio(),
            //'tag' => $object->getSelfTags(),
            'updated'   => $object->getModified()->format(DateTimeInterface::RFC3339),
            'url'       => $object->getUrl(Router::ABSOLUTE_URL),
            'endpoints' => [
                'sharedInbox' => Router::url('activitypub_inbox', type: Router::ABSOLUTE_URL),
            ],
        ];

        // Avatar
        try {
            $avatar       = Avatar::getAvatar($object->getId());
            $attr['icon'] = [
                'type'      => 'Image',
                'summary'   => 'Small Avatar',
                'name'      => \is_null($avatar->getTitle()) ? null : 'small-' . $avatar->getTitle(),
                'mediaType' => $avatar->getAttachment()->getMimetype(),
                'url'       => $avatar->getUrl(size: 'small', type: Router::ABSOLUTE_URL),
            ];
            $attr['image'] = [
                [
                    'type'      => 'Image',
                    'summary'   => 'Medium Avatar',
                    'name'      => \is_null($avatar->getTitle()) ? null : 'medium-' . $avatar->getTitle(),
                    'mediaType' => $avatar->getAttachment()->getMimetype(),
                    'url'       => $avatar->getUrl(size: 'medium', type: Router::ABSOLUTE_URL),
                ],
                [
                    'type'      => 'Image',
                    'summary'   => 'Full Avatar',
                    'name'      => $avatar->getTitle(),
                    'mediaType' => $avatar->getAttachment()->getMimetype(),
                    'url'       => $avatar->getUrl(size: 'full', type: Router::ABSOLUTE_URL),
                ],
            ];
        } catch (Exception) {
            // No icon for this actor
        }

        if ($object->isGroup()) {
            if ($object->getRoles() & ActorLocalRoles::PRIVATE_GROUP) {
                $attr['private'] = true;
            }
        }

        $type = self::jsonToType($attr);
        Event::handle('ActivityPubAddActivityStreamsTwoData', [$type->get('type'), &$type]);
        return $type->toJson($options);
    }
}
