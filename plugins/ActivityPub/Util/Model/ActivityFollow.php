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
use App\Core\DB;
use App\Entity\Activity as GSActivity;
use App\Util\Exception\ClientException;
use Component\Subscription\Entity\ActorSubscription;
use Component\Subscription\Subscription;
use Component\Subscription\Subscription as SubscriptionComponent;
use DateTime;
use InvalidArgumentException;
use Plugin\ActivityPub\Entity\ActivitypubActivity;
use Plugin\ActivityPub\Util\Explorer;

/**
 * This class handles translation between JSON and ActivityPub Follows
 *
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActivityFollow extends Activity
{
    protected static function handle_core_activity(\App\Entity\Actor $actor, AbstractObject $type_activity, mixed $type_object, ?ActivitypubActivity &$ap_act): ActivitypubActivity
    {
        if ($type_object instanceof AbstractObject) {
            $subscribed = Actor::fromJson($type_object)->getActorId();
        } elseif ($type_object instanceof \App\Entity\Actor) {
            $subscribed = $type_object;
        } else {
            throw new InvalidArgumentException('Follow{:Object} should be either an AbstractObject or an Actor.');
        }
        // Execute Subscribe
        $act = Subscription::subscribe($actor, $subscribed, 'ActivityPub');
        if (\is_null($act)) {
            // The other server lost track of it, or of our answer. Keep the activity, under its new URI
            $subscribed_id = \is_int($subscribed) ? $subscribed : $subscribed->getId();
            $act           = DB::findBy(
                GSActivity::class,
                ['verb' => 'subscribe', 'actor_id' => $actor->getId(), 'object_type' => \App\Entity\Actor::schemaName(), 'object_id' => $subscribed_id],
                order_by: ['id' => 'DESC'],
                limit: 1,
            )[0] ?? throw new ClientException('You are already subscribed to this actor.');
            foreach (DB::findBy(ActivitypubActivity::class, ['activity_id' => $act->getId()]) as $previous) {
                DB::remove($previous);
            }
        }
        SubscriptionComponent::refreshSubscriptionCount($actor, $subscribed);

        // Store ActivityPub Activity
        $ap_act = ActivitypubActivity::create([
            'activity_id'  => $act->getId(),
            'activity_uri' => $type_activity->get('id'),
            'created'      => new DateTime($type_activity->get('published') ?? 'now'),
            'modified'     => new DateTime(),
        ]);
        DB::persist($ap_act);
        return $ap_act;
    }

    /**
     * Undo a follow which we never got or stored under another URI. There may be nothing to do
     */
    protected static function handle_undo_unknown(\App\Entity\Actor $actor, AbstractObject $type_activity, AbstractObject $follow, ?ActivitypubActivity &$ap_act): void
    {
        $followed = Explorer::getOneFromUri($follow->get('object'), try_online: false);
        $act      = DB::findBy(
            GSActivity::class,
            ['verb' => 'subscribe', 'actor_id' => $actor->getId(), 'object_type' => \App\Entity\Actor::schemaName(), 'object_id' => $followed->getId()],
            order_by: ['id' => 'DESC'],
            limit: 1,
        )[0] ?? null;
        if (!\is_null($act) && DB::count(ActorSubscription::class, ['subscriber_id' => $actor->getId(), 'subscribed_id' => $followed->getId()]) > 0) {
            self::handle_undo($actor, $type_activity, $act, $ap_act);
        }
    }

    public static function handle_undo(\App\Entity\Actor $actor, AbstractObject $type_activity, GSActivity $type_object, ?ActivitypubActivity &$ap_act): ActivitypubActivity
    {
        // Execute Unsubscribe
        $act = Subscription::unsubscribe($actor, $type_object->getObjectId(), 'ActivityPub');
        if (\is_null($act)) {
            throw new ClientException('You are already unsubscribed of this actor.');
        }
        SubscriptionComponent::refreshSubscriptionCount($actor, $type_object->getObjectId());

        // Store ActivityPub Activity
        $ap_act = ActivitypubActivity::create([
            'activity_id'  => $act->getId(),
            'activity_uri' => $type_activity->get('id'),
            'created'      => new DateTime($type_activity->get('published') ?? 'now'),
            'modified'     => new DateTime(),
        ]);
        DB::persist($ap_act);
        return $ap_act;
    }
}
