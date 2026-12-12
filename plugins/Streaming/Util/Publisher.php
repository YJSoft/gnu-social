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

namespace Plugin\Streaming\Util;

use App\Entity\Note;
use App\Util\Common;
use Component\Notification\Entity\Notification;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Plugin\MastodonApi\Util\Id;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Tells the streaming command about what's stored
 *
 * Only after the request, or whatever it was, as before that it can be in a transaction, and others wouldn't see it. If it
 * was undone then they find nothing, so there's no need to know
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
class Publisher implements EventSubscriberInterface
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private static array $pending = [];

    /**
     * @param array<string, mixed> $message
     */
    public static function add(array $message): void
    {
        self::$pending[json_encode($message)] = $message;
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof Note) {
            self::add(['type' => 'note', 'id' => $entity->getId()]);
        } elseif ($entity instanceof Notification) {
            self::add(['type' => 'notification', 'id' => $entity->getActivityId(), 'target' => $entity->getTargetId()]);
        }
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof Note
            && \array_key_exists('rendered', $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity))
            && !\array_key_exists(json_encode(['type' => 'note', 'id' => $entity->getId()]), self::$pending)) {
            self::add(['type' => 'edit', 'id' => $entity->getId()]);
        }
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof Note) {
            self::add(['type' => 'delete', 'id' => Id::of($entity), 'uuid' => $entity->getUuid()]);
        }
    }

    public function send(): void
    {
        $pending       = self::$pending;
        self::$pending = [];
        if ($pending === [] || !Common::config('streaming', 'enabled') || !file_exists($path = Common::config('streaming', 'socket'))) {
            return;
        }
        // If it's not running there's no one to tell, so it doesn't matter
        $socket = @stream_socket_client("udg://{$path}", $code, $message, 1);
        if ($socket === false) {
            return;
        }
        stream_set_blocking($socket, false);
        foreach ($pending as $json => $_) {
            @fwrite($socket, $json);
        }
        fclose($socket);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE          => ['send', -1000],
            ConsoleEvents::TERMINATE         => ['send', -1000],
            WorkerMessageHandledEvent::class => ['send', -1000],
            WorkerMessageFailedEvent::class  => ['send', -1000],
        ];
    }
}
