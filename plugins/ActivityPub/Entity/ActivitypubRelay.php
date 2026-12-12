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

namespace Plugin\ActivityPub\Entity;

use ActivityPhp\Type\AbstractObject;
use App\Core\DB;
use App\Core\Entity;
use App\Core\Queue;
use App\Core\Router;
use App\Util\Common;
use DateTimeInterface;
use Plugin\ActivityPub\Util\InstanceActor;

/**
 * A relay this instance uses: it's sent every public note from here, and sends us those of the others who use it.
 *
 * Works as in Mastodon, where the relay is followed by asking its inbox to follow the public collection
 *
 * @copyright 2026 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActivitypubRelay extends Entity
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private int $id;
    private string $inbox_url;
    private string $state       = self::IDLE;
    private ?string $follow_uri = null;
    private ?int $actor_id      = null;
    private DateTimeInterface $created;
    private DateTimeInterface $modified;

    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setInboxUrl(string $inbox_url): self
    {
        $this->inbox_url = $inbox_url;
        return $this;
    }

    public function getInboxUrl(): string
    {
        return $this->inbox_url;
    }

    public function setState(string $state): self
    {
        $this->state = $state;
        return $this;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function setFollowUri(?string $follow_uri): self
    {
        $this->follow_uri = $follow_uri;
        return $this;
    }

    public function getFollowUri(): ?string
    {
        return $this->follow_uri;
    }

    public function setActorId(?int $actor_id): self
    {
        $this->actor_id = $actor_id;
        return $this;
    }

    public function getActorId(): ?int
    {
        return $this->actor_id;
    }

    public function setCreated(DateTimeInterface $created): self
    {
        $this->created = $created;
        return $this;
    }

    public function getCreated(): DateTimeInterface
    {
        return $this->created;
    }

    public function setModified(DateTimeInterface $modified): self
    {
        $this->modified = $modified;
        return $this;
    }

    public function getModified(): DateTimeInterface
    {
        return $this->modified;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    /**
     * Not in use
     */
    public const IDLE = 'idle';

    /**
     * Asked, but it didn't answer yet
     */
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    private const PUBLIC_COLLECTION = 'https://www.w3.org/ns/activitystreams#Public';

    public function isEnabled(): bool
    {
        return $this->getState() === self::ACCEPTED;
    }

    /**
     * Ask the relay to accept us. Needs a flush
     */
    public function enable(): void
    {
        $this->setFollowUri(self::newUri());
        $this->setState(self::PENDING);
        $this->send($this->follow());
    }

    /**
     * Tell the relay to stop. Needs a flush
     */
    public function disable(): void
    {
        $this->send([
            'id'     => self::newUri(),
            'type'   => 'Undo',
            'actor'  => InstanceActor::get()->getUri(),
            'object' => $this->follow(),
        ]);
        $this->setState(self::IDLE);
        $this->setFollowUri(null);
    }

    /**
     * Others must not be able to guess it, as answering with it is how the relay is accepted
     */
    private static function newUri(): string
    {
        return Router::url('activity_view', ['activity_id' => Common::uuid()], Router::ABSOLUTE_URL);
    }

    private function follow(): array
    {
        return [
            'id'     => $this->getFollowUri(),
            'type'   => 'Follow',
            'actor'  => InstanceActor::get()->getUri(),
            'object' => self::PUBLIC_COLLECTION,
        ];
    }

    private function send(array $activity): void
    {
        Queue::enqueue(
            payload: [InstanceActor::get(), json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', ...$activity], \JSON_UNESCAPED_SLASHES), $this->getInboxUrl()],
            queue: 'ActivitypubAccept', // It only has to be delivered as it is
            priority: false,
        );
    }

    /**
     * @return self[]
     */
    public static function allEnabled(): array
    {
        return DB::findBy(self::class, ['state' => self::ACCEPTED]);
    }

    /**
     * Whether the actor is a relay in use here
     */
    public static function isRelay(ActivitypubActor $ap_actor): bool
    {
        foreach (self::allEnabled() as $relay) {
            if ($relay->getActorId() === $ap_actor->getActorId() || $relay->getInboxUrl() === $ap_actor->getInboxUri()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Handle the answer to what we asked, if that's what it is
     *
     * @param AbstractObject $answer an Accept or Reject
     *
     * @return bool whether it was
     */
    public static function handleAnswer(ActivitypubActor $ap_actor, AbstractObject $answer): bool
    {
        $follow = $answer->get('object');
        $uri    = $follow instanceof AbstractObject ? $follow->get('id') : $follow;
        $relay  = \is_string($uri) && $uri !== '' ? DB::findOneBy(self::class, ['follow_uri' => $uri], return_null: true) : null;
        if (\is_null($relay)) {
            return false;
        }
        $relay->setState($answer->get('type') === 'Accept' ? self::ACCEPTED : self::REJECTED);
        $relay->setActorId($ap_actor->getActorId());
        DB::persist($relay);
        DB::flush();
        return true;
    }

    public static function schemaDef(): array
    {
        return [
            'name'        => 'activitypub_relay',
            'description' => 'Relays that public notes are sent to and received from',
            'fields'      => [
                'id'         => ['type' => 'serial', 'not null' => true],
                'inbox_url'  => ['type' => 'text', 'not null' => true, 'description' => 'where the relay gets activities'],
                'state'      => ['type' => 'varchar', 'length' => 16, 'not null' => true, 'default' => 'idle', 'description' => 'idle, pending, accepted or rejected'],
                'follow_uri' => ['type' => 'text', 'description' => 'URI of the activity with which we asked to use it'],
                'actor_id'   => ['type' => 'int', 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'one to one', 'description' => 'who answered'],
                'created'    => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
                'modified'   => ['type' => 'timestamp', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was modified'],
            ],
            'primary key' => ['id'],
            'unique keys' => ['activitypub_relay_inbox_url_key' => ['inbox_url']],
        ];
    }
}
