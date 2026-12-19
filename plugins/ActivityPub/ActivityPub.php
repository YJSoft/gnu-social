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

namespace Plugin\ActivityPub;

use ActivityPhp\Type;
use ActivityPhp\Type\AbstractObject;
use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use App\Core\HTTPClient;

use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Modules\Plugin;
use App\Core\Queue;
use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Exception\BugFoundException;
use App\Util\Exception\NotFoundException;
use App\Util\Formatting;
use App\Util\Nickname;
use Component\Collection\Util\Controller\OrderedCollection;
use Component\FreeNetwork\Entity\FreeNetworkActorProtocol;
use Component\FreeNetwork\Util\Discovery;
use Component\FreeNetwork\Util\WebfingerResource;
use Component\FreeNetwork\Util\WebfingerResource\WebfingerResourceActor;
use Component\Moderation\Entity\Report;
use Component\Moderation\Moderation;
use Component\Subscription\Subscription;
use EventResult;
use Exception;
use InvalidArgumentException;
use Plugin\ActivityPub\Controller\Inbox;
use Plugin\ActivityPub\Controller\NodeInfo;
use Plugin\ActivityPub\Controller\Outbox;
use Plugin\ActivityPub\Controller\QuoteAuthorization;
use Plugin\ActivityPub\Controller\Relays;
use Plugin\ActivityPub\Entity\ActivitypubActivity;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubObject;
use Plugin\ActivityPub\Entity\ActivitypubPendingReply;
use Plugin\ActivityPub\Entity\ActivitypubQuote;
use Plugin\ActivityPub\Entity\ActivitypubQuoteAuthorization;
use Plugin\ActivityPub\Entity\ActivitypubRelay;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Forwarded;
use Plugin\ActivityPub\Util\HTTPSignature;
use Plugin\ActivityPub\Util\InstanceActor;
use Plugin\ActivityPub\Util\LinkedDataSignature;
use Plugin\ActivityPub\Util\Model;
use Plugin\ActivityPub\Util\OrderedCollectionController;
use Plugin\ActivityPub\Util\Quote;
use Plugin\ActivityPub\Util\Response\ActivityResponse;
use Plugin\ActivityPub\Util\Response\ActorResponse;
use Plugin\ActivityPub\Util\Response\NoteResponse;
use Plugin\ActivityPub\Util\TypeResponse;
use Plugin\ActivityPub\Util\Validator\contentLangModelValidator;
use Plugin\ActivityPub\Util\Validator\manuallyApprovesFollowersModelValidator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;
use XRD\Document as XRDDocument;
use XRD\Element\Link as XRDLink;

/**
 * Adds ActivityPub support to GNU social when enabled
 *
 * @copyright 2018-2019, 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class ActivityPub extends Plugin
{
    // ActivityStreams 2.0 Accept Headers
    public static array $accept_headers = [
        'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
        'application/activity+json',
        'application/json',
        'application/ld+json',
    ];

    // So that this isn't hardcoded everywhere
    public const PUBLIC_TO = [
        'https://www.w3.org/ns/activitystreams#Public',
        'Public',
        'as:Public',
    ];
    public const HTTP_CLIENT_HEADERS = [
        'Accept'     => 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
        'User-Agent' => 'GNUsocialBot ' . GNUSOCIAL_VERSION . ' - ' . GNUSOCIAL_PROJECT_URL,
    ];

    public static function version(): string
    {
        return '3.0.0';
    }

    public static array $activity_streams_two_context = [
        'https://www.w3.org/ns/activitystreams',
        'https://w3id.org/security/v1',
        ['gs' => 'https://www.gnu.org/software/social/ns#'],
        ['litepub' => 'http://litepub.social/ns#'],
        ['chatMessage' => 'litepub:chatMessage'],
        [
            'Hashtag'                   => 'as:Hashtag',
            'ChatMessage'               => 'litepub:ChatMessage',
            'manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers',
            'canonical'                 => 'gs:canonical',
            'private'                   => 'gs:private',
            'gts'                       => 'https://gotosocial.org/ns#',
            'interactionPolicy'         => ['@id' => 'gts:interactionPolicy', '@type' => '@id'],
            'canQuote'                  => ['@id' => 'gts:canQuote', '@type' => '@id'],
            'automaticApproval'         => ['@id' => 'gts:automaticApproval', '@type' => '@id'],
        ],
        [
            'inConversation' => [
                '@id'   => 'gs:inConversation',
                '@type' => '@id',
            ],
        ],
    ];

    public function onInitializePlugin(): EventResult
    {
        Event::handle('ActivityStreamsTwoContext', [&self::$activity_streams_two_context]);
        self::$activity_streams_two_context = array_values(array_unique(self::$activity_streams_two_context, \SORT_REGULAR)); // With gaps it would be an object in JSON
        return Event::next;
    }

    public function onQueueActivitypubInbox(ActivitypubActor $ap_actor, Actor $actor, string|AbstractObject $type): EventResult
    {
        if (Moderation::isSuspended($actor)) {
            return Event::stop; // Nothing is accepted from them
        }
        $type     = \is_string($type) ? Model::jsonToType($type) : $type;
        $object   = $type->get('object');
        $name     = $type->get('type');
        $is_relay = ActivitypubRelay::isRelay($ap_actor);
        if ($type->get('actor') !== $ap_actor->getUri()) {
            Forwarded::handle($ap_actor, $type);
            return Event::stop;
        }
        if ($name === 'Flag') {
            // A report about some of ours, usually sent by the server itself. What we don't know isn't ours
            $objects = [];
            foreach (Model\Note::uris($type->get('object')) as $uri) {
                $known = self::findKnown($uri);
                if ($known instanceof Actor || $known instanceof Note) {
                    $objects[] = $known;
                }
            }
            $content = $type->get('content');
            $id      = $type->get('id');
            Moderation::receiveFlag($actor, $objects, \is_string($content) ? strip_tags($content) : null, \is_string($id) ? $id : null);
            return Event::stop;
        }
        if ($name === 'Announce' && $is_relay) {
            // It's just how some relays tell about a note, and not something that they like
            foreach (Model\Note::uris($object) as $uri) {
                if (\is_null(self::findKnown($uri))) {
                    Forwarded::import($uri);
                }
            }
            return Event::stop;
        }
        if (\in_array($name, ['Accept', 'Reject'])) {
            if (!ActivitypubRelay::handleAnswer($ap_actor, $type) && $name === 'Reject') {
                self::followRejected($actor, $object);
            }
            return Event::stop; // Nothing to do when it's accepted, as we didn't wait for it
        }
        if ($name === 'QuoteRequest') {
            Quote::handleRequest($ap_actor, $actor, $type);
            return Event::stop;
        }
        if ($name === 'Delete' && !\is_null($uri = Model\Note::uris($object)[0] ?? null) && Quote::handleRevocation($ap_actor, $uri)) {
            return Event::stop;
        }

        // Whether the actor has authority over it is checked for each type
        // Store Activity
        $ap_act = Model\Activity::fromJson($type, ['source' => 'ActivityPub']);
        FreeNetworkActorProtocol::protocolSucceeded(
            'activitypub',
            $ap_actor->getActorId(),
            Discovery::normalize($actor->getNickname() . '@' . parse_url($ap_actor->getInboxUri(), \PHP_URL_HOST)),
        );

        DB::flush();
        if (\is_null($ap_act)) {
            return Event::stop; // Nothing to do for this type
        }

        if ($name === 'Follow') {
            self::acceptFollow($type, $ap_actor, $ap_act->getActivity());
        }

        $act         = $ap_act->getActivity();
        $att_targets = $ap_act->getAttentionTargets();
        if ($act->getObjectType() === 'note' && ($followers_only = Model\Note::takeFollowersOnlyTargets($act->getObjectId())) !== []) {
            // Following someone gives an attention to their followers-only notes, so they can be seen, not a notification of each
            $att_targets = array_values(array_filter($att_targets, fn (Actor $target) => !\in_array($target->getId(), $followers_only, true)));
        }
        if ($att_targets !== []) {
            if (Event::handle('ActivityPubNewNotification', [$actor, $act, $att_targets, _m('{actor_id} triggered a notification via ActivityPub.', ['{actor_id}' => $actor->getId()])]) === Event::next) {
                Event::handle('NewNotification', [$actor, $act, $att_targets, _m('{actor_id} triggered a notification via ActivityPub.', ['{nickname}' => $actor->getId()])]);
            }
        }

        return Event::stop;
    }

    /**
     * We consider it accepted until told otherwise, which can also be long after
     */
    private static function followRejected(Actor $followed, mixed $follow): void
    {
        $follower = null;
        if ($follow instanceof AbstractObject && \is_string($uri = $follow->get('actor'))) {
            $follower = self::findKnown($uri);
        } elseif (\is_string($follow)) {
            $activity = self::findKnown($follow);
            $follower = $activity instanceof Activity && $activity->getVerb() === 'subscribe' && $activity->getObjectId() === $followed->getId()
                ? $activity->getActor()
                : null;
        }
        if ($follower instanceof Actor && $follower->getIsLocal() && !\is_null(Subscription::unsubscribe($follower, $followed, 'ActivityPub'))) {
            DB::flush();
            Subscription::refreshSubscriptionCount($follower, $followed);
        }
    }

    public function onQueueActivitypubQuote(int $note_id, int $depth): EventResult
    {
        Quote::check($note_id, $depth);
        return Event::stop;
    }

    /**
     * Show what the note quotes
     */
    public function onShowNoteContent(Request $request, Note $note, array &$res): EventResult
    {
        $quoted = $note->getIsLocal() ? null : ActivitypubQuote::getByNoteId($note->getId())?->getQuoted();
        if (!\is_null($quoted) && $quoted->getScope() === VisibilityScope::EVERYWHERE) {
            $res[] = Formatting::twigRenderFile('activitypub/quote.html.twig', ['note' => $quoted]);
        }
        return Event::next;
    }

    public function onQueueActivitypubRefreshActor(int $actor_id): EventResult
    {
        try {
            ActivitypubActor::refresh($actor_id);
        } catch (Exception $e) {
            // It will be tried again when someone looks at the profile
            Log::info("Could not update the profile of the actor {$actor_id}: {$e->getMessage()}");
        }
        return Event::stop;
    }

    /**
     * Show what only remote profiles have
     *
     * @param array{actor: ?Actor} $vars
     * @param string[]             $res
     */
    public function onAppendCardProfile(array $vars, array &$res): EventResult
    {
        $actor = $vars['actor'];
        if (\is_null($actor) || $actor->getIsLocal()) {
            return Event::next;
        }
        $ap_actor = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()], return_null: true);
        if (!\is_null($ap_actor)) {
            $ap_actor->refreshIfOld();
            if (!\is_null($ap_actor->getFields())) {
                $res['activitypub_fields'] = Formatting::twigRenderFile('activitypub/profile_fields.html.twig', ['fields' => json_decode($ap_actor->getFields(), true)]);
            }
        }
        return Event::next;
    }

    /**
     * Until we tell that the follow was accepted, the other server only considers it a request and doesn't
     * show anything from us. Any follow is accepted, as subscribing doesn't need approval here
     */
    private static function acceptFollow(AbstractObject $follow, ActivitypubActor $follower, Activity $activity): void
    {
        $followed = Actor::getById($activity->getObjectId());
        if (!$followed->getIsLocal()) {
            return;
        }
        $accept = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => "{$followed->getUri()}#accepts/follows/{$activity->getId()}",
            'type'     => 'Accept',
            'actor'    => $followed->getUri(),
            'object'   => [
                'id'     => $follow->get('id'),
                'type'   => 'Follow',
                'actor'  => $follower->getUri(),
                'object' => $followed->getUri(),
            ],
        ];
        Queue::enqueue(
            payload: [$followed, json_encode($accept, \JSON_UNESCAPED_SLASHES), $follower->getInboxUri()],
            queue: 'ActivitypubAccept',
            priority: false,
        );
    }

    /**
     * If it can't be delivered this throws, so it's tried again later
     *
     * @param mixed[] $retry_args
     */
    public function onQueueActivitypubAccept(Actor $sender, string $accept, string $inbox, array &$retry_args): EventResult
    {
        self::postman($sender, $accept, $inbox);
        return Event::stop;
    }

    /**
     * This code executes when GNU social creates the page routing, and we hook
     * on this event to add our Inbox and Outbox handler for ActivityPub.
     *
     * @param Router $r the router that was initialized
     */
    public function onAddRoute(Router $r): EventResult
    {
        $r->connect(
            'activitypub_inbox',
            '/inbox.json',
            Inbox::class,
            options: ['format' => self::$accept_headers[0]],
        );
        $r->connect(
            'activitypub_actor_inbox',
            '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/inbox.json',
            [Inbox::class, 'actorInbox'],
            options: ['format' => self::$accept_headers[0]],
        );
        $r->connect(
            'activitypub_actor_outbox',
            '/actor/{actor_id<' . Actor::PUBLIC_ID_REGEX . '>}/outbox.json',
            [Outbox::class, 'viewOutboxByActorId'],
            options: ['accept' => self::$accept_headers, 'format' => self::$accept_headers[0]],
        );
        $r->connect(
            'activitypub_quote_authorization',
            '/object/quote-authorization/{uuid<' . Router::UUID_REGEX . '>}',
            [QuoteAuthorization::class, 'show'],
        );
        $r->connect('activitypub_nodeinfo_discovery', '/.well-known/nodeinfo', [NodeInfo::class, 'discovery']);
        $r->connect('activitypub_nodeinfo', '/nodeinfo/2.0', [NodeInfo::class, 'show']);
        $r->connect('activitypub_relays', '/admin/relays', [Relays::class, 'manage']);
        return Event::next;
    }

    /**
     * Fill Actor->getUrl() calls with correct URL coming from ActivityPub
     */
    public function onStartGetActorUri(Actor $actor, int $type, ?string &$url): EventResult
    {
        if (
            // Is remote?
            !$actor->getIsLocal()
            // Is in ActivityPub?
            && !\is_null($ap_actor = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()], return_null: true))
            // We can only provide a full URL (anything else wouldn't make sense)
            && $type === Router::ABSOLUTE_URL
        ) {
            $url = $ap_actor->getUri();
            return Event::stop;
        }

        return Event::next;
    }

    /**
     * Fill Actor->canAdmin() for Actors that came from ActivityPub
     */
    public function onFreeNetworkActorCanAdmin(Actor $actor, Actor $other, bool &$canAdmin): EventResult
    {
        // Are both in AP?
        if (
            !\is_null($ap_actor = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()], return_null: true))
            && !\is_null($ap_other = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $other->getId()], return_null: true))
        ) {
            // Are they both in the same server?
            $canAdmin = parse_url($ap_actor->getUri(), \PHP_URL_HOST) === parse_url($ap_other->getUri(), \PHP_URL_HOST);
            return Event::stop;
        }

        return Event::next;
    }

    /**
     * Overload core endpoints to make resources available in ActivityStreams 2.0
     *
     * @throws Exception
     */
    public function onControllerResponseInFormat(string $route, array $accept_header, array $vars, ?Response &$response = null): EventResult
    {
        if (\count(array_intersect(self::$accept_headers, $accept_header)) === 0) {
            return Event::next;
        }
        switch ($route) {
            case 'actor_view_id':
            case 'person_actor_view_id':
            case 'person_actor_view_nickname':
            case 'group_actor_view_id':
            case 'group_actor_view_nickname':
                $response = ActorResponse::handle($vars['actor']);
                break;
            case 'activity_view':
                $response = ActivityResponse::handle($vars['activity']);
                break;
            case 'note_view':
                $response = NoteResponse::handle($vars['note']);
                break;
            case 'activitypub_actor_outbox':
                $response = new TypeResponse($vars['type']);
                break;
            default:
                if (Event::handle('ActivityPubActivityStreamsTwoResponse', [$route, $vars, &$response]) !== Event::stop) {
                    if (is_subclass_of($vars['controller'][0], OrderedCollection::class)) {
                        $response = new TypeResponse(OrderedCollectionController::fromControllerVars($vars)['type']);
                    } else {
                        $response = new JsonResponse(['error' => 'Unknown Object cannot be represented.']);
                    }
                }
        }
        return Event::stop;
    }

    /**
     * Add ActivityStreams 2 Extensions
     */
    public function onActivityPubValidateActivityStreamsTwoData(string $type_name, array &$validators): EventResult
    {
        switch ($type_name) {
            case 'Person':
                $validators['manuallyApprovesFollowers'] = manuallyApprovesFollowersModelValidator::class;
                break;
            case 'Note':
                $validators['contentLang'] = contentLangModelValidator::class;
                break;
        }
        return Event::next;
    }

    public function onNoteDeleteRelated(Note &$note, Actor $actor): EventResult
    {
        $pending = DB::findOneBy(ActivitypubPendingReply::class, ['note_id' => $note->getId()], return_null: true);
        if (!\is_null($pending)) {
            DB::remove($pending);
        }
        foreach ([ActivitypubQuote::class, ActivitypubQuoteAuthorization::class] as $entity) {
            foreach (DB::findBy($entity, ['note_id' => $note->getId()]) as $related) {
                DB::remove($related);
            }
        }
        Cache::delete(ActivitypubQuote::cacheKey($note->getId()));
        if ($note->getIsLocal() && $note->getScope() === VisibilityScope::EVERYWHERE) {
            self::$deleted_public_notes[$note->getId()] = true;
        }
        return Event::next;
    }

    /**
     * Those deleted in this request. Once that's done we can't know who could see them
     */
    private static array $deleted_public_notes = [];

    /**
     * Relays get everything that's public, even when no one in another server follows who made it
     *
     * @param Actor[] $targets
     */
    public function onNewNotificationEnd(Actor $sender, Activity $activity, array $targets, ?string $reason = null): EventResult
    {
        if (!$sender->getIsLocal() || $activity->getSource() === 'ActivityPub' || !self::isForRelays($activity)) {
            return Event::next;
        }
        foreach (ActivitypubRelay::allEnabled() as $relay) {
            Queue::enqueue(payload: [$sender, $activity, $relay->getInboxUrl()], queue: 'ActivitypubRelay', priority: false);
        }
        return Event::next;
    }

    private static function isForRelays(Activity $activity): bool
    {
        $is_public = fn (): bool => $activity->getObjectType()                                                === Note::schemaName()
            && DB::findOneBy(Note::class, ['id' => $activity->getObjectId()], return_null: true)?->getScope() === VisibilityScope::EVERYWHERE;
        return match ($activity->getVerb()) {
            'create', 'repeat' => $is_public(),
            'delete'           => \array_key_exists($activity->getObjectId(), self::$deleted_public_notes),
            'undo'             => $activity->getObjectType() === Activity::schemaName() && $activity->getObject()->getVerb() === 'repeat',
            default            => false,
        };
    }

    /**
     * If it can't be delivered this throws, so it's tried again later
     *
     * @param mixed[] $retry_args
     */
    public function onQueueActivitypubRelay(Actor $sender, Activity $activity, string $inbox, array &$retry_args): EventResult
    {
        if (DB::count(ActivitypubRelay::class, ['inbox_url' => $inbox, 'state' => ActivitypubRelay::ACCEPTED]) === 0) {
            return Event::stop; // No longer in use
        }
        try {
            // It's passed on as it is, so it has to be signed to be believed
            $data = LinkedDataSignature::sign($sender, Model::toType($activity)->toArray());
        } catch (Exception $e) {
            Log::warning("ActivityPub: activity {$activity->getId()} can't be relayed: {$e->getMessage()}", [$e]);
            return Event::stop;
        }
        self::postman($sender, json_encode($data, \JSON_UNESCAPED_SLASHES), $inbox);
        return Event::stop;
    }

    // FreeNetworkComponent Events

    /**
     * Let FreeNetwork Component know we exist and which class to use to call the freeNetworkDistribute method
     */
    public function onAddFreeNetworkProtocol(array &$protocols): EventResult
    {
        if (!\in_array('\Plugin\ActivityPub\ActivityPub', $protocols)) {
            $protocols[] = '\Plugin\ActivityPub\ActivityPub';
        }
        return Event::next;
    }

    /**
     * The FreeNetwork component will call this function to pull ActivityPub objects by URI
     *
     * @param string $uri Query
     *
     * @return null|Actor|Note what was found, or null if there's nothing supported there
     */
    public static function freeNetworkGrabRemote(string $uri, ?Actor $on_behalf_of = null): null|Actor|Note
    {
        try {
            if (!Common::isValidHttpUrl($uri)) {
                return preg_match('/^' . Nickname::WEBFINGER_FMT . '$/', Formatting::removePrefix($uri, 'acct:')) === 1
                    ? DB::wrapInTransaction(fn () => ActivitypubActor::getByAddr($uri))
                    : null;
            }
            $object = self::getObjectByUri($uri, try_online: true, on_behalf_of: $on_behalf_of);
            if ($object instanceof AbstractObject) {
                $type = $object->get('type');
                if (\array_key_exists($type, Model\Actor::$_as2_actor_type_to_gs_actor_type)) {
                    $object = DB::wrapInTransaction(fn () => Explorer::getOneFromUri($object->get('id')));
                } elseif (\in_array($type, Model\Note::SUPPORTED_TYPES)) {
                    $object = DB::wrapInTransaction(fn () => Model\Note::fromJson($object));
                } else {
                    $object = DB::wrapInTransaction(fn () => Model\Activity::fromJson($object));
                }
            }
            if ($object instanceof ActivitypubActivity) {
                $object = $object->getActivity();
            }
            if ($object instanceof Activity) {
                $object = $object->getObject();
            }
            return $object instanceof Note || $object instanceof Actor ? $object : null;
        } catch (Throwable $e) {
            // May be invalid input, we can safely ignore in this case
            Log::info("ActivityPub: Couldn't get {$uri}: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * If it can't be delivered this throws, so it's tried again later
     *
     * @param Actor[] $to_actors
     * @param mixed[] $retry_args
     */
    public function onQueueActivitypubPostman(
        Actor $sender,
        Activity $activity,
        string $inbox,
        array $to_actors,
        array &$retry_args,
    ): EventResult {
        try {
            $data = Model::toType($activity);
        } catch (Exception $e) {
            // Trying again wouldn't help. It may be something that isn't supposed to leave this server
            Log::warning("ActivityPub: activity {$activity->getId()} can't be federated: {$e->getMessage()}", [$e]);
            return Event::stop;
        }
        if ($sender->isGroup()) { // When the sender is a group,
            if ($activity->getVerb() === 'subscribe') {
                // Regular postman happens
            } elseif ($activity->getVerb() === 'undo' && $data->get('object')->get('type') === 'Follow') {
                // Regular postman happens
            } else {
                // For every other activity sent by a Group, we have to wrap it in a transient Announce activity
                $data = Type::create('Announce', [
                    '@context' => 'https://www.w3.org/ns/activitystreams',
                    'actor'    => $sender->getUri(type: Router::ABSOLUTE_URL),
                    'object'   => $data,
                ]);
            }
        }
        $data = $data->toArray();
        if ($activity->getObjectType() === Note::schemaName() && array_intersect(self::PUBLIC_TO, (array) ($data['to'] ?? [])) !== []) {
            // So that they can pass it on, for instance to who follows the author of the note this replies to
            try {
                $data = LinkedDataSignature::sign($sender, $data);
            } catch (InvalidArgumentException $e) {
                Log::info("ActivityPub: activity {$activity->getId()} is sent without its own signature: {$e->getMessage()}");
            }
        }
        if (self::postman($sender, json_encode($data, \JSON_UNESCAPED_SLASHES), $inbox)) {
            foreach ($to_actors as $actor) {
                if ($actor->isPerson()) {
                    FreeNetworkActorProtocol::protocolSucceeded(
                        'activitypub',
                        $actor,
                        Discovery::normalize($actor->getNickname() . '@' . parse_url($inbox, \PHP_URL_HOST)),
                    );
                }
            }
        }
        return Event::stop;
    }

    /**
     * The FreeNetwork component will call this function to distribute this instance's activities
     *
     * @throws ClientExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    public static function freeNetworkDistribute(Actor $sender, Activity $activity, array $targets, ?string $reason = null): void
    {
        $to_addr = [];
        foreach ($targets as $actor) {
            if (FreeNetworkActorProtocol::canIActor('activitypub', $actor->getId())) {
                // Sometimes FreeNetwork can allow us to actor even though we don't have an internal representation of
                // the actor, that could for example mean that OStatus handled this actor while we were deactivated
                // On next interaction this should be resolved, for now continue
                if (\is_null($ap_target = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()], return_null: true))) {
                    Log::info('FreeNetwork wrongly told ActivityPub that it can handle actor id: ' . $actor->getId() . ' you might want to keep an eye on it.');
                    continue;
                }
                $to_addr[$ap_target->getInboxSharedUri() ?? $ap_target->getInboxUri()][] = $actor;
            } else {
                continue;
            }
        }

        foreach ($to_addr as $inbox => $to_actors) {
            Queue::enqueue(
                payload: [$sender, $activity, $inbox, $to_actors],
                queue: 'ActivitypubPostman',
                priority: false,
            );
        }
    }

    /**
     * Internal tool to sign and send activities out
     *
     * @throws Exception if it wasn't accepted but could be if it's sent again
     *
     * @return bool Whether it was accepted
     */
    private static function postman(Actor $sender, string $json_activity, string $inbox): bool
    {
        Log::debug('ActivityPub Postman: Delivering ' . $json_activity . ' to ' . $inbox);

        $headers  = HTTPSignature::sign($sender, $inbox, $json_activity);
        $response = HTTPClient::post($inbox, ['headers' => $headers, 'body' => $json_activity]);
        $status   = $response->getStatusCode();
        if (\in_array($status, [400, 401])) {
            // It may only understand the newer way of signing
            $again = HTTPClient::post($inbox, ['headers' => HTTPSignature::signMessage($sender, $inbox, $json_activity), 'body' => $json_activity]);
            if (HTTPClient::statusCodeIsOkay($again)) {
                $response = $again;
                $status   = $again->getStatusCode();
            }
        }
        $answer = mb_substr($response->getContent(throw: false), 0, 500);
        Log::debug("ActivityPub Postman: Delivery result with status code {$status}: {$answer}");
        if (($status >= 200 && $status < 300) || $status === 409) {
            return true;
        }
        $error = "ActivityPub Postman: {$inbox} answered with {$status}: {$answer}";
        // The inbox is gone, or it doesn't want this
        if ($status >= 400 && $status < 500 && !\in_array($status, [401, 408, 429])) {
            Log::warning($error);
            return false;
        }
        throw new Exception($error);
    }

    /**
     * Tell every server we know, and the relays, that one of ours is gone, so that they delete what they have of theirs.
     * Its notes were each deleted before, telling who got them
     */
    public function onModerationLocalAccountDeleted(Actor $actor): EventResult
    {
        $uri  = $actor->getUri(type: Router::ABSOLUTE_URL);
        $json = json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => "{$uri}#delete",
            'type'     => 'Delete',
            'actor'    => $uri,
            'object'   => $uri,
            'to'       => ['https://www.w3.org/ns/activitystreams#Public'],
        ], \JSON_UNESCAPED_SLASHES);
        $inboxes = [];
        foreach (DB::dql('SELECT ap FROM ' . ActivitypubActor::class . ' ap') as $ap) {
            $inboxes[$ap->getInboxSharedUri() ?? $ap->getInboxUri()] = true;
        }
        foreach (ActivitypubRelay::allEnabled() as $relay) {
            $inboxes[$relay->getInboxUrl()] = true;
        }
        $ours = parse_url(Router::url('root', type: Router::ABSOLUTE_URL), \PHP_URL_HOST);
        foreach (array_keys($inboxes) as $inbox) {
            if (parse_url($inbox, \PHP_URL_HOST) !== $ours) {
                Queue::enqueue(payload: [$actor, $json, $inbox], queue: 'ActivitypubSignedPostman', priority: false);
            }
        }
        return Event::next;
    }

    /**
     * Send a report to the server of who it's about, as this server rather than as who made it, as Mastodon does
     *
     * @param Note[] $notes
     */
    public function onModerationForwardReport(Report $report, Actor $target, array $notes): EventResult
    {
        $ap_target = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $target->getId()], return_null: true);
        if (\is_null($ap_target)) {
            return Event::next;
        }
        $instance = InstanceActor::get();
        $id       = Router::url('root', type: Router::ABSOLUTE_URL) . 'moderation/flags/' . bin2hex(random_bytes(16));
        $objects  = [$ap_target->getUri()];
        foreach ($notes as $note) {
            try {
                $objects[] = self::getUriByObject($note);
            } catch (Exception) {
                // Then only the account
            }
        }
        $json = json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id'       => $id,
            'type'     => 'Flag',
            'actor'    => $instance->getUri(type: Router::ABSOLUTE_URL),
            'object'   => $objects,
            'content'  => $report->getComment() ?? '',
        ], \JSON_UNESCAPED_SLASHES);
        $report->setUri($id);
        Queue::enqueue(payload: [$instance, $json, $ap_target->getInboxSharedUri() ?? $ap_target->getInboxUri()], queue: 'ActivitypubSignedPostman', priority: false);
        return Event::next;
    }

    /**
     * Send something already made, such as the Delete of an account, which isn't stored as an activity
     *
     * @param mixed[] $retry_args
     */
    public function onQueueActivitypubSignedPostman(Actor $sender, string $json, string $inbox, array &$retry_args): EventResult
    {
        self::postman($sender, $json, $inbox);
        return Event::stop;
    }

    /**
     * Create the keys right away. If we only did when first signing something, other servers could
     * ask for the public key (to verify what we've signed) before it's stored
     */
    public function onSuccessfulLocalUserRegistration(Actor $actor, LocalUser $user): EventResult
    {
        ActivitypubRsa::getByActor($actor);
        return Event::next;
    }

    // WebFinger Events

    /**
     * Other servers check who signs what we ask them for
     */
    public function onStartGetWebFingerResource(string $resource, ?WebfingerResource &$target = null, array $args = []): EventResult
    {
        if (mb_strtolower(urldecode($resource)) === 'acct:' . InstanceActor::NICKNAME . '@' . mb_strtolower(Common::config('site', 'server'))) {
            $target = new WebfingerResourceActor(InstanceActor::get());
            return Event::stop;
        }
        return Event::next;
    }

    /**
     * Add a way to get to the relays from the site settings
     *
     * @param array<array{title: string, desc: string, url: string}> $links
     */
    public function onPopulateAdminLinks(array &$links): EventResult
    {
        $links[] = ['title' => _m('Relays'), 'desc' => _m('Share public notes with other servers through a relay'), 'url' => Router::url('activitypub_relays')];
        return Event::next;
    }

    /**
     * Add activity+json mimetype to WebFinger
     */
    public function onEndWebFingerProfileLinks(XRDDocument $xrd, Actor $object): EventResult
    {
        if ($object->isPerson() || InstanceActor::is($object)) {
            $link = new XRDLink(
                rel: 'self',
                href: $object->getUri(Router::ABSOLUTE_URL),//Router::url('actor_view_id', ['actor_id' => $object->getId()], Router::ABSOLUTE_URL),
                type: 'application/activity+json',
            );
            $xrd->links[] = clone $link;
        }
        return Event::next;
    }

    /**
     * When FreeNetwork component asks us to help with identifying Actors from XRDs
     */
    public function onFreeNetworkFoundXrd(XRDDocument $xrd, ?Actor &$actor = null): EventResult
    {
        $addr = null;
        foreach ($xrd->aliases as $alias) {
            if (Discovery::isAcct($alias)) {
                $addr = Discovery::normalize($alias);
            }
        }
        if (\is_null($addr)) {
            return Event::next;
        } else {
            if (!FreeNetworkActorProtocol::canIAddr('activitypub', $addr)) {
                return Event::next;
            }
        }
        try {
            $actor = ActivitypubActor::fromXrd($addr, $xrd);
            FreeNetworkActorProtocol::protocolSucceeded('activitypub', $actor, $addr);
            return Event::stop;
        } catch (Exception $e) {
            Log::error('ActivityPub Actor from URL Mention check failed: ' . $e->getMessage());
            return Event::next;
        }
    }

    // Discovery Events

    /**
     * When FreeNetwork component asks us to help with identifying Actors from URIs
     */
    public function onFreeNetworkFindMentions(string $target, ?Actor &$actor = null): EventResult
    {
        try {
            if (FreeNetworkActorProtocol::canIAddr('activitypub', $addr = Discovery::normalize($target))) {
                $actor = DB::wrapInTransaction(fn () => ActivitypubActor::getByAddr($addr));
                FreeNetworkActorProtocol::protocolSucceeded('activitypub', $actor->getId(), $addr);
                return Event::stop;
            } else {
                return Event::next;
            }
        } catch (Exception $e) {
            Log::error('ActivityPub WebFinger Mention check failed.', [$e]);
            return Event::next;
        }
    }

    /**
     * Where people can see the profile of someone from another server
     */
    public function onGetRemoteActorProfileUrl(Actor $actor, string &$url): EventResult
    {
        $found = DB::findOneBy(ActivitypubActor::class, ['actor_id' => $actor->getId()], return_null: true)?->getUrl();
        if (!\is_null($found) && Common::isValidHttpUrl($found)) {
            $url = $found;
            return Event::stop;
        }
        return Event::next;
    }

    /**
     * @return string got from URI
     */
    public static function getUriByObject(mixed $object): string
    {
        switch ($object::class) {
            case Note::class:
                if ($object->getIsLocal()) {
                    return $object->getUrl();
                } else {
                    // Try known remote objects
                    $known_object = DB::findOneBy(ActivitypubObject::class, ['object_type' => 'note', 'object_id' => $object->getId()], return_null: true);
                    if ($known_object instanceof ActivitypubObject) {
                        return $known_object->getObjectUri();
                    } else {
                        throw new BugFoundException('ActivityPub cannot generate an URI for a stored note.', [$object, $known_object]);
                    }
                }
                // no break
            case Actor::class:
                return $object->getUri();
            case Activity::class:
                // Try known remote activities
                $known_activity = DB::findOneBy(ActivitypubActivity::class, ['activity_id' => $object->getId()], return_null: true);
                if (!\is_null($known_activity)) {
                    return $known_activity->getActivityUri();
                } else {
                    return Router::url('activity_view', ['activity_id' => $object->getPublicId()], Router::ABSOLUTE_URL);
                }
                // no break
            default:
                throw new InvalidArgumentException('ActivityPub::getUriByObject found a limitation with: ' . var_export($object, true));
        }
    }

    /**
     * Whether two URIs belong to the same host, i.e. whether one may speak for the other
     */
    public static function sameAuthority(mixed $a, mixed $b): bool
    {
        if (!\is_string($a) || !\is_string($b)) {
            return false;
        }
        $a = parse_url($a, \PHP_URL_HOST);
        $b = parse_url($b, \PHP_URL_HOST);
        return !empty($a) && !empty($b) && mb_strtolower($a) === mb_strtolower($b);
    }

    /**
     * Something that we already have, or null
     */
    public static function findKnown(string $uri): mixed
    {
        try {
            return self::getObjectByUri($uri, try_online: false);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Get a Note from ActivityPub URI, if it doesn't exist, attempt to fetch it
     * This should only be necessary internally.
     *
     * @throws ClientExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     *
     * @return null|Actor|mixed|Note got from URI
     */
    public static function getObjectByUri(string $resource, bool $try_online = true, ?Actor $on_behalf_of = null): mixed
    {
        // Try known object
        $known_object = DB::findOneBy(ActivitypubObject::class, ['object_uri' => $resource], return_null: true);
        if (!\is_null($known_object)) {
            return $known_object->getObject();
        }

        // Try known activity
        $known_activity = DB::findOneBy(ActivitypubActivity::class, ['activity_uri' => $resource], return_null: true);
        if (!\is_null($known_activity)) {
            return $known_activity->getActivity();
        }

        // Try a local Note. Must be before the actors, as the Explorer gives who wrote it
        $resource_parts = parse_url($resource);
        if (Common::isValidHttpUrl($resource) && $resource_parts['host'] === Common::config('site', 'server')) {
            try {
                $match = Router::match($resource_parts['path'] ?? '/');
            } catch (Exception) {
                $match = []; // Not something of ours, or not with this method
            }
            if (($match['_route'] ?? null) === 'note_view') {
                return DB::findOneBy(Note::class, ['id' => Note::idFromPublic($match['note_id'])], return_null: true)
                    ?? throw new NotFoundException("There's no local note {$resource}.");
            }
        }

        // Try Actor
        try {
            return Explorer::getOneFromUri($resource, try_online: false, on_behalf_of: $on_behalf_of);
        } catch (Exception) {
            // Ignore, this is brute forcing, it's okay not to find
        }

        // Is it a HTTP URL?
        if (Common::isValidHttpUrl($resource)) {
            $resource_parts = parse_url($resource);
            // If it is local
            if ($resource_parts['host'] === Common::config('site', 'server')) {
                // Try Local Note
                $local_note = DB::findOneBy(Note::class, ['url' => $resource], return_null: true);
                if (!\is_null($local_note)) {
                    return $local_note;
                }

                // Try local Activity
                try {
                    $match          = Router::match($resource_parts['path']);
                    $local_activity = DB::findOneBy(Activity::class, ['id' => Activity::idFromPublic($match['activity_id'])], return_null: true);
                    if (!\is_null($local_activity)) {
                        return $local_activity;
                    } else {
                        throw new InvalidArgumentException('Tried to retrieve a non-existent local activity.');
                    }
                } catch (Exception) {
                    // Ignore, this is brute forcing, it's okay not to find
                }

                throw new BugFoundException('ActivityPub failed to retrieve local resource: "' . $resource . '". This is a big issue.');
            } else {
                // Then it's remote
                if (!$try_online) {
                    throw new Exception("Remote resource {$resource} not found without online resources.");
                }

                $response = Explorer::get($resource, $on_behalf_of);
                // If it was deleted
                if ($response->getStatusCode() == 410) {
                    //$obj = Type::create('Tombstone', ['id' => $resource]);
                    return null;
                } elseif (!HTTPClient::statusCodeIsOkay($response)) { // If it is unavailable
                    throw new Exception('Non Ok Status Code for given Object id.');
                } else {
                    $type = Model::jsonToType($response->getContent());
                    if (!self::sameAuthority($type->get('id'), $response->getInfo('url'))) {
                        throw new Exception('Remote object claims an id from another host.');
                    }
                    return $type;
                }
            }
        }

        return null;
    }
}
