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

namespace Component\Subscription;

use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Modules\Component;
use App\Core\Router;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\DuplicateFoundException;
use App\Util\Exception\NotFoundException;
use App\Util\Exception\ServerException;
use Component\Notification\Entity\Attention;
use Component\Subscription\Controller\Subscribers as SubscribersController;
use Component\Subscription\Controller\Subscriptions as SubscriptionsController;
use EventResult;
use Symfony\Component\HttpFoundation\Request;

class Subscription extends Component
{
    public function onAddRoute(Router $r): EventResult
    {
        $r->connect(id: 'actor_subscribe_add', uri_path: '/actor/subscribe/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}', target: [SubscribersController::class, 'subscribersAdd']);
        $r->connect(id: 'actor_subscribe_remove', uri_path: '/actor/unsubscribe/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}', target: [SubscribersController::class, 'subscribersRemove']);
        $r->connect(id: 'actor_subscriptions_id', uri_path: '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/subscriptions', target: [SubscriptionsController::class, 'subscriptionsByActorId']);
        $r->connect(id: 'actor_subscribers_id', uri_path: '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/subscribers', target: [SubscribersController::class, 'subscribersByActorId']);
        return Event::next;
    }

    /**
     * To use after Subscribe/Unsubscribe and DB::flush()
     *
     * @param Actor|int|LocalUser $subject The Actor who subscribed or unsubscribed
     * @param Actor|int|LocalUser $object  The Actor who was subscribed or unsubscribed from
     *
     * @return array{bool, bool}
     */
    public static function refreshSubscriptionCount(int|Actor|LocalUser $subject, int|Actor|LocalUser $object): array
    {
        $subscriber_id = \is_int($subject) ? $subject : $subject->getId();
        $subscribed_id = \is_int($object) ? $object : $object->getId();

        $cache_subscriber = Cache::delete(Actor::cacheKeys($subscriber_id)['subscribed']);
        $cache_subscribed = Cache::delete(Actor::cacheKeys($subscribed_id)['subscribers']);

        return [$cache_subscriber, $cache_subscribed];
    }

    /**
     * Persists a new Subscription Entity from Subject to Object (Actor being subscribed) and Activity
     *
     * A new notification is then handled, informing all interested Actors of this action
     *
     * @param Actor|int|LocalUser $subject The actor performing the subscription
     * @param Actor|int|LocalUser $object  The target of the subscription
     *
     * @throws DuplicateFoundException
     * @throws NotFoundException
     * @throws ServerException
     *
     * @return null|Activity a new Activity if changes were made
     *
     * @see self::refreshSubscriptionCount() to delete cache after this action
     */
    public static function subscribe(int|Actor|LocalUser $subject, int|Actor|LocalUser $object, string $source = 'web'): ?Activity
    {
        $subscriber_id = \is_int($subject) ? $subject : $subject->getId();
        $subscribed_id = \is_int($object) ? $object : $object->getId();
        $opts          = [
            'subscriber_id' => $subscriber_id,
            'subscribed_id' => $subscribed_id,
        ];
        $subscription = DB::findOneBy(table: Entity\ActorSubscription::class, criteria: $opts, return_null: true);
        $activity     = null;
        if (\is_null($subscription)) {
            DB::persist($subscription = Entity\ActorSubscription::create($opts));
            $activity = Activity::create([
                'actor_id'    => $subscriber_id,
                'verb'        => 'subscribe',
                'object_type' => Actor::schemaName(),
                'object_id'   => $subscribed_id,
                'source'      => $source,
            ]);
            DB::persist($activity);
            DB::persist(Attention::create(['object_type' => Activity::schemaName(), 'object_id' => $activity->getId(), 'target_id' => $subscribed_id]));

            Event::handle('NewNotification', [
                \is_int($subject) ? $subject : Actor::getById($subscriber_id),
                $activity,
                [$subscribed_id],
                $reason = _m('{subject} subscribed to {object}.', ['{subject}' => $activity->getActorId(), '{object}' => $activity->getObjectId()]),
            ]);
            Event::handle('NewSubscriptionEnd', [$subject, $activity, $object, $reason]);
        }
        return $activity;
    }

    /**
     * Removes the Subscription Entity created beforehand, by the same Actor, and on the same object
     *
     * Informs all interested Actors of this action, handling out the NewNotification event
     *
     * @param Actor|int|LocalUser $subject The actor undoing the subscription
     * @param Actor|int|LocalUser $object  The target of the subscription
     *
     * @throws DuplicateFoundException
     * @throws NotFoundException
     * @throws ServerException
     *
     * @return null|Activity a new Activity if changes were made
     *
     * @see self::refreshSubscriptionCount() to delete cache after this action
     */
    public static function unsubscribe(int|Actor|LocalUser $subject, int|Actor|LocalUser $object, string $source = 'web'): ?Activity
    {
        $subscriber_id = \is_int($subject) ? $subject : $subject->getId();
        $subscribed_id = \is_int($object) ? $object : $object->getId();
        $opts          = [
            'subscriber_id' => $subscriber_id,
            'subscribed_id' => $subscribed_id,
        ];
        $subscription = DB::findOneBy(table: Entity\ActorSubscription::class, criteria: $opts, return_null: true);
        $activity     = null;
        if (!\is_null($subscription)) {
            // Remove Subscription
            DB::remove($subscription);
            $previous_follow_activity = DB::findBy(Activity::class, ['verb' => 'subscribe', 'actor_id' => $subscriber_id, 'object_type' => Actor::schemaName(), 'object_id' => $subscribed_id], order_by: ['id' => 'DESC'])[0];
            // Store Activity
            $activity = Activity::create([
                'actor_id'    => $subscriber_id,
                'verb'        => 'undo',
                'object_type' => Activity::schemaName(),
                'object_id'   => $previous_follow_activity->getId(),
                'source'      => $source,
            ]);
            DB::persist($activity);

            DB::persist(Attention::create(['object_type' => Activity::schemaName(), 'object_id' => $activity->getId(), 'target_id' => $subscribed_id]));
            Event::handle('NewNotification', [
                \is_int($subject) ? $subject : Actor::getById($subscriber_id),
                $activity,
                [$subscribed_id],
                _m('{subject} unsubscribed from {object}.', ['{subject}' => $activity->getActorId(), '{object}' => $previous_follow_activity->getObjectId()]),
            ]);
        }
        return $activity;
    }

    /**
     * Provides ``\App\templates\cards\profile\view.html.twig`` an **additional action** to be performed **on the given
     * Actor** (which the profile card of is currently being rendered).
     *
     * In the case of ``\App\Component\Subscription``, the action added allows a **LocalUser** to **subscribe** or
     * **unsubscribe** a given **Actor**.
     *
     * @param Actor                                                                 $object  The Actor on which the action is to be performed
     * @param array<array{url: string, title: string, classes: string, id: string}> $actions
     *                                                                                       An array containing all actions added to the
     *                                                                                       current profile, this event adds an action to it
     *
     * @throws DuplicateFoundException
     * @throws NotFoundException
     * @throws ServerException
     */
    public function onAddProfileActions(Request $request, Actor $object, array &$actions): EventResult
    {
        // Action requires a user to be logged in
        // We know it's a LocalUser, which has the same id as Actor
        // We don't want the Actor to unfollow itself
        if ((\is_null($subject = Common::user())) || ($subject->getId() === $object->getId())) {
            return Event::next;
        }

        // Let's retrieve from here this subject came from to redirect it to previous location
        $from = $request->query->has('from')
                ? $request->query->get('from')
                : $request->getPathInfo();

        // Who is the subject attempting to subscribe to?
        $object_id = $object->getId();

        // The id of both the subject and object
        $opts = [
            'subscriber_id' => $subject->getId(),
            'subscribed_id' => $object_id,
        ];

        // If subject is not subbed to object already, then route it to add subscription
        // Else, route to remove subscription
        $subscribe_action_url = ($not_subscribed_already = \is_null(DB::findOneBy(table: Entity\ActorSubscription::class, criteria: $opts, return_null: true))) ? Router::url(
            'actor_subscribe_add',
            [
                'actor_id' => $object_id,
                'from'     => $from . '#profile-' . $object->getPublicId(),
            ],
            Router::ABSOLUTE_PATH,
        ) : Router::url(
            'actor_subscribe_remove',
            [
                'actor_id' => $object_id,
                'from'     => $from . '#profile-' . $object->getPublicId(),
            ],
            Router::ABSOLUTE_PATH,
        );

        // Finally, create an array with proper keys set accordingly
        // to provide Profile Card template, the info it needs in order to render it properly
        $action_extra_class = $not_subscribed_already ? 'add-actor-button-container' : 'remove-actor-button-container';
        $title              = $not_subscribed_already
            ? _m('Subscribe to {nickname}', ['{nickname}' => $object->getNickname()])
            : _m('Unsubscribe from {nickname}', ['{nickname}' => $object->getNickname()]);
        $subscribe_action   = [
            'url'     => $subscribe_action_url,
            'title'   => $title,
            'label'   => $not_subscribed_already ? _m('Subscribe') : _m('Unsubscribe'),
            'classes' => 'button-container note-actions-unset ' . $action_extra_class,
            'id'      => 'add-actor-button-container-' . $object_id,
        ];

        $actions[] = $subscribe_action;

        return Event::next;
    }
}
