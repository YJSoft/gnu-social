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
use App\Core\Cache;
use App\Core\DB;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Queue;
use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Activity;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\HTML;
use Component\Notification\Entity\Attention;
use Exception;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Entity\ActivitypubQuote;
use Plugin\ActivityPub\Entity\ActivitypubQuoteAuthorization;

/**
 * Quotes made in other servers
 *
 * There isn't a single way to say it: Mastodon and others follow FEP-044f, where who's quoted is asked for permission, and
 * the rest just mention the URI of what they quote, each with its own property
 *
 * @see https://codeberg.org/fediverse/fep/src/branch/main/fep/044f/fep-044f.md
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
abstract class Quote
{
    private const PROPERTIES = ['quote', '_misskey_quote', 'quoteUrl', 'quoteUri', 'quoteURL'];

    /**
     * What's quoted can have quotes itself, so stop somewhere
     */
    private const MAX_DEPTH = 2;

    private static function uri(AbstractObject $type_note): ?string
    {
        foreach (self::PROPERTIES as $property) {
            $uri = Model\Note::uris($type_note->get($property))[0] ?? null;
            if (!\is_null($uri)) {
                return Common::isValidHttpUrl($uri) && mb_strlen($uri) <= 2000 ? $uri : null;
            }
        }
        // As a link, see FEP-e232
        foreach (\is_array($tags = $type_note->get('tag') ?? []) ? $tags : [$tags] as $tag) {
            if ($tag instanceof AbstractObject && $tag->get('type') === 'Link'
                                               && array_intersect((array) $tag->get('rel'), ['https://misskey-hub.net/ns#_misskey_quote', 'https://w3id.org/fep/044f#quote', 'http://fedibird.com/ns#quoteUri']) !== []
                                               && \is_string($uri = $tag->get('href')) && Common::isValidHttpUrl($uri)) {
                return $uri;
            }
        }
        return null;
    }

    /**
     * Store what a note quotes, which is checked later. Needs a flush
     *
     * @param int $depth how many quotes brought us here
     *
     * @return string[] links to what's quoted
     */
    public static function handle(Note $note, AbstractObject $type_note, int $depth = 0): array
    {
        $uri           = self::uri($type_note);
        $quote         = DB::findOneBy(ActivitypubQuote::class, ['note_id' => $note->getId()], return_null: true);
        $authorization = Model\Note::uris($type_note->get('quoteAuthorization'))[0] ?? null;
        Cache::delete(ActivitypubQuote::cacheKey($note->getId()));
        if (\is_null($uri)) {
            if (!\is_null($quote)) {
                DB::remove($quote);
            }
            return [];
        }

        $html      = $type_note->get('content') ?? '';
        $links     = [$uri];
        $cleaned   = self::withoutLink(\is_string($html) ? $html : '', $uri, $links);
        $rendered  = $cleaned                                    === $html ? null : HTML::sanitize($cleaned);
        $unchanged = !\is_null($quote) && $quote->getQuotedUri() === $uri && $quote->getAuthorizationUri() === $authorization;
        $quote ??= ActivitypubQuote::create(['note_id' => $note->getId()]);
        $quote->setQuotedUri($uri);
        $quote->setAuthorizationUri($authorization);
        $quote->setRendered($rendered);
        if ($unchanged && $quote->getState() === ActivitypubQuote::ACCEPTED) {
            $note->setRendered($rendered ?? $note->getRendered());
        } else {
            $quote->setState(ActivitypubQuote::PENDING);
            Queue::enqueue(payload: [$note->getId(), $depth], queue: 'ActivitypubQuote', priority: false);
        }
        DB::persist($quote);
        return $links;
    }

    /**
     * Servers add a link to what's quoted for those who don't support quotes
     *
     * @param string[] $links where to add those that were removed
     */
    private static function withoutLink(string $html, string $uri, array &$links): string
    {
        $find = function (array $match) use (&$links): string {
            preg_match_all('/href="([^"]+)"/', $match[0], $hrefs);
            array_push($links, ...array_map('html_entity_decode', $hrefs[1]));
            return '';
        };
        return preg_replace_callback([
            '%<(p|span) class="quote-inline">.*?</\1>%s',
            '%(?:<br\s*/?>\s*)*\bRE: <a [^>]*href="' . preg_quote(htmlspecialchars($uri), '%') . '"[^>]*>.*?</a>%s',
        ], $find, $html) ?? $html;
    }

    /**
     * Find out if a quote can be shown, getting what's quoted if needed
     *
     * @throws Exception if it has to be tried again
     */
    public static function check(int $note_id, int $depth): void
    {
        $note  = DB::findOneBy(Note::class, ['id' => $note_id], return_null: true);
        $quote = DB::findOneBy(ActivitypubQuote::class, ['note_id' => $note_id], return_null: true);
        if (\is_null($note) || \is_null($quote)) {
            return; // It was deleted in the meantime
        }
        if ($quote->getState() !== ActivitypubQuote::PENDING) {
            return;
        }
        $quoted = ActivityPub::getObjectByUri($quote->getQuotedUri(), try_online: $depth < self::MAX_DEPTH);
        if ($quoted instanceof AbstractObject && \in_array($quoted->get('type'), Model\Note::SUPPORTED_TYPES)) {
            $quoted = DB::wrapInTransaction(fn () => Model\Note::fromJson($quoted, ['quote_depth' => $depth + 1]));
        }
        $accepted = $quoted instanceof Note
            && $quoted->getId() !== $note->getId()
            && $quoted->getScope() === VisibilityScope::EVERYWHERE
            && self::isAllowed($note, $quoted, $quote);

        $quote->setState($accepted ? ActivitypubQuote::ACCEPTED : ActivitypubQuote::REJECTED);
        if ($accepted) {
            $quote->setQuotedId($quoted->getId());
            if (!\is_null($quote->getRendered())) {
                $note->setRendered($quote->getRendered());
                DB::persist($note);
            }
        }
        DB::persist($quote);
        DB::flush();
        Cache::delete(ActivitypubQuote::cacheKey($note_id));
        Cache::delete(Note::cacheKeys($note_id)['note']);
        if ($accepted) {
            self::notify($note, $quoted);
        }
    }

    private static function isAllowed(Note $note, Note $quoted, ActivitypubQuote $quote): bool
    {
        // Ours can be quoted by anyone. Whoever wants to show that we allowed it has to ask first, but that's for the others
        if ($quoted->getIsLocal() || $quoted->getActorId() === $note->getActorId()) {
            return true;
        }
        $author = $quoted->getActor()->getUri();
        if (!\is_null($uri = $quote->getAuthorizationUri())) {
            if (!ActivityPub::sameAuthority($uri, $author)) {
                return false;
            }
            $authorization = json_decode(Explorer::get($uri)->getContent(throw: false), true);
            $id            = fn (string $property): ?string => \is_array($value = $authorization[$property] ?? null) ? ($value['id'] ?? null) : $value;
            return \in_array('QuoteAuthorization', (array) ($authorization['type'] ?? []))
                && $id('id')                === $uri
                && $id('attributedTo')      === $author
                && $id('interactingObject') === ActivityPub::getUriByObject($note)
                && $id('interactionTarget') === ActivityPub::getUriByObject($quoted);
        }
        // Without one, it's up to what the author says about it, if anything
        $document = json_decode(Explorer::get(ActivityPub::getUriByObject($quoted))->getContent(throw: false), true);
        if (!\is_array($document)) {
            return false;
        }
        $policy = $document['interactionPolicy']['canQuote'] ?? null;
        return \is_null($policy)
            || array_intersect((array) ($policy['automaticApproval'] ?? $policy['always'] ?? []), ActivityPub::PUBLIC_TO) !== [];
    }

    /**
     * Tell who was quoted
     */
    private static function notify(Note $note, Note $quoted): void
    {
        $author = $quoted->getActor();
        $actor  = $note->getActor();
        if (!$author->getIsLocal() || !$author->isPerson() || $author->getId() === $actor->getId()
            // The note was already for them
            || \in_array($author->getId(), $note->getAttentionTargetIds())) {
            return;
        }
        $criteria = ['actor_id' => $actor->getId(), 'verb' => 'create', 'object_type' => Note::schemaName(), 'object_id' => $note->getId()];
        $activity = DB::findBy(Activity::class, $criteria, limit: 1)[0] ?? null;
        if (\is_null($activity)) {
            DB::persist($activity = Activity::create([...$criteria, 'source' => 'ActivityPub']));
        }
        DB::persist(Attention::create(['object_type' => Note::schemaName(), 'object_id' => $note->getId(), 'target_id' => $author->getId()]));
        DB::flush();
        Event::handle('NewNotification', [$actor, $activity, [$author], _m('{actor_id} quoted your note in {note_id}.', ['actor_id' => $actor->getId(), 'note_id' => $note->getId()])]);
    }

    /**
     * Answer to who asks to quote a note of ours
     *
     * @param AbstractObject $request a QuoteRequest
     */
    public static function handleRequest(ActivitypubActor $ap_actor, Actor $actor, AbstractObject $request): void
    {
        $quoted_uri  = Model\Note::uris($request->get('object'))[0]     ?? null;
        $quoting_uri = Model\Note::uris($request->get('instrument'))[0] ?? null;
        if (\is_null($quoted_uri) || !ActivityPub::sameAuthority($quoting_uri, $ap_actor->getUri()) || !ActivityPub::sameAuthority($request->get('id'), $ap_actor->getUri())) {
            throw new Exception('Invalid quote request.');
        }
        $quoted = ActivityPub::getObjectByUri($quoted_uri, try_online: false);
        if (!$quoted instanceof Note || !$quoted->getIsLocal() || !$quoted->isVisibleTo($actor)) {
            return; // As if it didn't exist
        }
        $author = $quoted->getActor();
        $answer = [
            '@context' => ['https://www.w3.org/ns/activitystreams', ['QuoteRequest' => 'https://w3id.org/fep/044f#QuoteRequest']],
            'type'     => 'Reject',
            'actor'    => $author->getUri(),
            'to'       => $ap_actor->getUri(),
            'object'   => [
                'id'         => $request->get('id'),
                'type'       => 'QuoteRequest',
                'actor'      => $ap_actor->getUri(),
                'object'     => $quoted->getUrl(),
                'instrument' => $quoting_uri,
            ],
        ];
        $accept = $quoted->getScope() === VisibilityScope::EVERYWHERE && !$author->hasBlocked($actor);
        if ($accept) {
            $criteria      = ['note_id' => $quoted->getId(), 'quoting_uri' => $quoting_uri];
            $authorization = DB::findOneBy(ActivitypubQuoteAuthorization::class, $criteria, return_null: true);
            if (\is_null($authorization)) {
                DB::persist($authorization = ActivitypubQuoteAuthorization::create([...$criteria, 'uuid' => Common::uuid()]));
                DB::flush();
            }
            $answer = [...$answer, 'type' => 'Accept', 'result' => $authorization->getUri()];
        }
        $answer['id'] = Router::url('activity_view', ['activity_id' => Common::uuid()], Router::ABSOLUTE_URL);
        Queue::enqueue(
            payload: [$author, json_encode($answer, \JSON_UNESCAPED_SLASHES), $ap_actor->getInboxUri()],
            queue: 'ActivitypubAccept',
            priority: false,
        );

        // We may not get the note otherwise, if nobody here follows who made it
        if ($accept && !(ActivityPub::findKnown($quoting_uri) instanceof Note)) {
            $instrument = $request->get('instrument');
            if (!$instrument instanceof AbstractObject || !$instrument->has('attributedTo')) {
                try {
                    $instrument = ActivityPub::getObjectByUri($quoting_uri, on_behalf_of: $author);
                } catch (Exception $e) {
                    Log::info("ActivityPub: couldn't get {$quoting_uri}, which quotes a note of ours: {$e->getMessage()}");
                    return;
                }
            }
            if ($instrument instanceof AbstractObject && \in_array($ap_actor->getUri(), Model\Note::uris($instrument->get('attributedTo')))) {
                DB::wrapInTransaction(fn () => Model\Note::fromJson($instrument));
            }
        }
    }

    /**
     * Who was quoted changed their mind
     *
     * @return bool whether it's what was deleted
     */
    public static function handleRevocation(ActivitypubActor $ap_actor, string $uri): bool
    {
        if (!ActivityPub::sameAuthority($uri, $ap_actor->getUri())) {
            return false;
        }
        $quotes = DB::findBy(ActivitypubQuote::class, ['authorization_uri' => $uri]);
        foreach ($quotes as $quote) {
            $quote->setState(ActivitypubQuote::REJECTED);
            DB::persist($quote);
            Cache::delete(ActivitypubQuote::cacheKey($quote->getNoteId()));
        }
        DB::flush();
        return $quotes !== [];
    }
}
