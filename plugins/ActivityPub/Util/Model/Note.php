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

use ActivityPhp\Type;

use ActivityPhp\Type\AbstractObject;
use App\Core\Cache;

use App\Core\DB;
use App\Core\Event;
use App\Core\GSFile;
use App\Core\HTTPClient;
use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Actor as GSActor;
use App\Entity\Note as GSNote;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\DuplicateFoundException;
use App\Util\Exception\NoSuchActorException;
use App\Util\Exception\ServerException;
use App\Util\Formatting;
use App\Util\HTML;
use App\Util\TemporaryFile;
use Component\Attachment\Entity\ActorToAttachment;
use Component\Attachment\Entity\AttachmentToNote;
use Component\Conversation\Conversation;
use Component\FreeNetwork\FreeNetwork;
use Component\Language\Entity\Language;
use Component\Notification\Entity\Attention;
use Component\Tag\Entity\NoteTag;
use Component\Tag\Tag;
use DateTime;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubObject;
use Plugin\ActivityPub\Entity\ActivitypubPendingReply;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Model;
use Plugin\ActivityPub\Util\Quote;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * This class handles translation between JSON and GSNotes
 *
 * @copyright 2021 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Note extends Model
{
    /**
     * What we can show as a note
     */
    public const SUPPORTED_TYPES = ['Note', 'ChatMessage', 'Article', 'Page', 'Question', 'Video', 'Audio', 'Image', 'Event'];

    /**
     * Those where the content is only a description, so there has to be a link to the original
     */
    private const LINKED_TYPES = ['Video', 'Audio', 'Image', 'Event'];

    private const MAX_TITLE_LENGTH = 129;

    /**
     * How far to go back in a conversation that we didn't know about
     */
    private const MAX_ANCESTORS = 20;

    /**
     * For each note fromJson stored, the local actors that only got an attention because they
     * follow the author (the note was addressed to the author's followers collection), and
     * weren't addressed or mentioned themselves. They need the attention, to see followers-only
     * notes, but it isn't something to notify them about, as it would for every post of whoever
     * they follow
     *
     * @var array<int, int[]> note id => actor ids
     */
    private static array $followers_only_targets = [];

    /**
     * The ids of the actors who shouldn't be notified of $note_id, given the attention they have
     * is only for following its author. Forgotten once asked
     *
     * @return int[]
     */
    public static function takeFollowersOnlyTargets(int $note_id): array
    {
        $ids = self::$followers_only_targets[$note_id] ?? [];
        unset(self::$followers_only_targets[$note_id]);
        return $ids;
    }

    /**
     * The URIs in a property that can have one, many, or objects with it
     *
     * @return string[]
     */
    public static function uris(mixed $value): array
    {
        $uris = array_map(
            fn (mixed $item) => $item instanceof AbstractObject ? ($item->get('id') ?? $item->get('href')) : $item,
            \is_array($value) ? array_values($value) : [$value],
        );
        return array_values(array_filter($uris, fn (mixed $uri) => \is_string($uri) && $uri !== ''));
    }

    /**
     * The page to see it in, as `url` can have links to it in many formats
     */
    private static function url(AbstractObject $type_note): string
    {
        foreach (\is_array($urls = $type_note->get('url')) ? $urls : [$urls] as $url) {
            if ($url instanceof AbstractObject) {
                $url = \in_array($url->get('mediaType'), [null, 'text/html']) ? $url->get('href') : null;
            }
            if (\is_string($url) && Common::isValidHttpUrl($url)) {
                return $url;
            }
        }
        return $type_note->get('id');
    }

    /**
     * The text of a note in any of the ways it can be given
     *
     * @return array{content: ?string, content_type: ?string, rendered: ?string, title: ?string, locale: ?string}
     */
    private static function text(AbstractObject $type_note, ?GSActor $actor): array
    {
        $map    = $type_note->get('contentMap');
        $html   = $type_note->get('content') ?? (\is_array($map) ? (array_values($map)[0] ?? null) : null);
        $html   = \is_array($html) ? ($html[0] ?? null) : $html; // There can be many, if it was normalised
        $html   = \is_string($html) ? $html : null;
        $locale = \is_array($map) && \count($map) === 1 ? (string) array_key_first($map) : null;
        if (\is_array($context = $type_note->get('@context'))) {
            $locale = array_column(array_filter($context, 'is_array'), '@language')[0] ?? $locale;
        }
        if ($locale === 'und') {
            $locale = null;
        }

        // Figure out the title of the note;
        // try 'name' first (GS), then 'summary' (Mastodon/GtS/Pleroma)
        $title = null;
        foreach (['name', 'summary'] as $property) {
            if (\is_null($title) && \is_string($value = $type_note->get($property))) {
                $value = trim(html_entity_decode(strip_tags($value), \ENT_QUOTES | \ENT_HTML5));
                $title = $value === '' ? null : (mb_strlen($value) <= self::MAX_TITLE_LENGTH ? $value : mb_substr($value, 0, self::MAX_TITLE_LENGTH - 1) . '…');
            }
        }

        $type = $type_note->get('type');
        if ($type === 'Question') {
            $options = array_filter(array_map(
                fn (mixed $option) => $option instanceof AbstractObject ? $option->get('name') : null,
                $type_note->get('oneOf') ?? $type_note->get('anyOf') ?? [],
            ), 'is_string');
            $html .= '<ul>' . implode('', array_map(fn (string $option) => '<li>' . htmlspecialchars($option) . '</li>', $options)) . '</ul>';
        }
        if (\in_array($type, [...self::LINKED_TYPES, 'Question'])) {
            $url = htmlspecialchars(self::url($type_note));
            $html .= "<p><a href=\"{$url}\">{$url}</a></p>";
        }

        $text = [
            'content'      => $html,
            'content_type' => \is_null($html) ? null : 'text/html',
            'rendered'     => \is_null($html) ? null : HTML::sanitize($html),
            'title'        => $title,
            'locale'       => $locale,
        ];
        $source = $type_note->get('source');
        $source = $source instanceof AbstractObject ? $source->toArray() : $source;
        if (\is_array($source) && \is_string($source['content'] ?? null) && \in_array($type, ['Note', 'ChatMessage', 'Article', 'Page'])) {
            $text['content_type'] = \is_string($source['mediaType'] ?? null) ? $source['mediaType'] : 'text/plain';
            $text['content']      = $source['content'];
            if (\is_null($text['rendered']) && !\is_null($actor)) {
                // It doesn't have the content pre-rendered, we can render it ourselves then
                Event::handle('RenderNoteContent', [$text['content'], $text['content_type'], &$text['rendered'], $actor, $locale, /*&$mentions = */ []]);
            }
        }
        return $text;
    }

    /**
     * The language, or the closest that we know
     */
    private static function language(string $locale): ?Language
    {
        foreach ([str_replace('-', '_', $locale), explode('-', $locale)[0]] as $candidate) {
            $language = DB::findOneBy(Language::class, ['locale' => $candidate], return_null: true);
            if (!\is_null($language)) {
                return $language;
            }
        }
        return null;
    }

    /**
     * Change a note of another server to its new version. The attachments and who it's for stay the same
     */
    public static function update(GSNote $note, AbstractObject $type_note): void
    {
        if ($type_note->get('id') !== ActivityPub::getUriByObject($note) || !\in_array($note->getActor()->getUri(), self::uris($type_note->get('attributedTo')))) {
            throw new Exception('This is another note.');
        }
        $note = DB::findOneBy(GSNote::class, ['id' => $note->getId()]); // It can come from the cache, and changes to that would be lost
        $text = self::text($type_note, $note->getActor());
        $note->setContent($text['content']);
        if (!\is_null($text['content_type'])) {
            $note->setContentType($text['content_type']);
        }
        $note->setRendered($text['rendered']);
        $note->setTitle($text['title']);
        $note->setModified(new DateTime());
        Quote::handle($note, $type_note);
        DB::persist($note);
        DB::flush();
        Cache::delete(GSNote::cacheKeys($note->getId())['note']);
        Event::handle('ActivityPubCreateOrUpdateNote', [$type_note, $note]);
    }

    /**
     * Create an Entity from an ActivityStreams 2.0 JSON string
     * This will persist a new GSNote
     *
     * @throws ClientException
     * @throws ClientExceptionInterface
     * @throws DuplicateFoundException
     * @throws NoSuchActorException
     * @throws RedirectionExceptionInterface
     * @throws ServerException
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    public static function fromJson(string|AbstractObject $json, array $options = []): GSNote
    {
        $depth           = $options['reply_depth'] ?? 0;
        $handleInReplyTo = function (AbstractObject|string $type_note) use ($depth): ?int {
            try {
                $parent_uri  = self::uris($type_note->get('inReplyTo'))[0] ?? null;
                $parent_note = \is_null($parent_uri) ? null : ActivityPub::getObjectByUri($parent_uri, try_online: $depth < self::MAX_ANCESTORS);
                if ($parent_note instanceof GSNote) {
                    return $parent_note->getId();
                } elseif ($parent_note instanceof AbstractObject && \in_array($parent_note->get('type'), self::SUPPORTED_TYPES)) {
                    $parent_note = self::fromJson($parent_note, ['reply_depth' => $depth + 1]);
                    DB::flush(); // Otherwise it isn't found when looking for its conversation
                    return $parent_note->getId();
                } else {
                    return null;
                }
            } catch (Exception $e) {
                Log::debug('ActivityStreams:Model:Note-> An error occurred retrieving parent note.', [$e]);
                // Sadly we won't be able to have this note inside the correct conversation for now,
                // it'll be moved there when we get the parent (see ActivitypubPendingReply)
                return null;
            }
        };

        $source    = $options['source'] ?? 'ActivityPub';
        $type_note = \is_string($json) ? self::jsonToType($json) : $json;
        // Some have more than one author, like videos with who uploaded it and the channel
        $type_note->set('attributedTo', self::uris($type_note->get('attributedTo'))[0] ?? null);
        if (!ActivityPub::sameAuthority($type_note->get('id'), $type_note->get('attributedTo'))) {
            throw new Exception('The author of this note has no authority over its id.');
        }
        $actor_id = null;
        $actor    = null;
        $to       = self::uris($type_note->get('to'));
        $cc       = self::uris($type_note->get('cc'));
        if ($json instanceof AbstractObject
            && \array_key_exists('test_authority', $options)
            && $options['test_authority']
            && \array_key_exists('actor_uri', $options)
        ) {
            $actor_uri = $options['actor_uri'];
            if ($actor_uri !== $type_note->get('attributedTo')) {
                if (parse_url($actor_uri)['host'] !== parse_url($type_note->get('attributedTo'))['host']) {
                    throw new Exception('You don\'t seem to have enough authority to create this note.');
                }
            } else {
                $actor    = $options['actor']    ?? null;
                $actor_id = $options['actor_id'] ?? $actor?->getId();
            }
        }

        if (\is_null($actor_id)) {
            $actor    = Explorer::getOneFromUri($type_note->get('attributedTo'));
            $actor_id = $actor->getId();
        }

        $text     = self::text($type_note, $actor);
        $language = \is_null($text['locale']) ? null : self::language($text['locale']);

        $map = [
            'is_local'    => false,
            'created'     => new DateTime($type_note->get('published') ?? 'now'),
            'title'       => $text['title'],
            'language_id' => \is_null($language) ? null : $language->getId(),
            'url'         => self::url($type_note),
            'actor_id'    => $actor_id,
            'reply_to'    => $reply_to = $handleInReplyTo($type_note),
            'modified'    => new DateTime(),
            'type'        => match ($type_note->get('type')) {
                'Article' => 'article',
                'Page'    => 'page',
                default   => 'note' // graceful degradation
            },
            'source' => $source,
        ];

        // Scope
        if (array_intersect(ActivityPub::PUBLIC_TO, $to) !== []) {
            // Public: Visible for all, shown in public feeds
            $map['scope'] = VisibilityScope::EVERYWHERE;
        } elseif (array_intersect(ActivityPub::PUBLIC_TO, $cc) !== []) {
            // Unlisted: Visible for all but not shown in public feeds
            // It isn't the note that dictates what feed is shown in but the feed, it only dictates who can access it.
            $map['scope'] = 'unlisted';
        } else {
            // Either Followers-only or Direct
            if ($type_note->get('type') === 'ChatMessage' // Is DM explicitly?
                || $cc                  === []) { // Only has TO targets
                $map['scope'] = VisibilityScope::MESSAGE;
            } else { // Then is collection
                $map['scope'] = VisibilityScope::COLLECTION;
            }
        }

        $explorer = new Explorer();

        // Who the given target refers to
        // Those that are in only for being in a followers collection, and those that were named
        $via_followers = [];
        $addressed     = [];
        $get_targets   = function (string $target) use ($explorer, &$via_followers, &$addressed): array {
            if (\in_array($target, ActivityPub::PUBLIC_TO)) {
                return [];
            }
            try {
                if (preg_match('#^(.+)/(?:followers|subscribers)/?$#', $target, $matches) === 1) {
                    // We only care about the ones here, which we know better than anyone, so don't go through the whole list
                    $followed    = Explorer::getOneFromUri($matches[1], try_online: false);
                    $subscribers = array_filter($followed->getSubscribers(), fn (GSActor $subscriber) => $subscriber->getIsLocal() && $subscriber->getId() !== $followed->getId());
                    foreach ($subscribers as $s) {
                        $via_followers[$s->getId()] = $s->getId();
                    }
                    return $subscribers;
                }
                $actors = $explorer->lookup($target);
                foreach ($actors as $a) {
                    $addressed[$a->getId()] = $a->getId();
                }
                return $actors;
            } catch (Exception $e) {
                Log::debug("ActivityPub->Model->Note->fromJson: Couldn't find who {$target} is", [$e]);
                return [];
            }
        };

        $attention_targets = [];
        foreach ($to as $target) {
            $actors = $get_targets($target);
            foreach ($actors as $a) {
                $attention_targets[$a->getId()] = $a;
            }
            // If $to is a group and note is unlisted, set note's scope as Group
            if (\count($actors) === 1 && reset($actors)->isGroup() && $map['scope'] === 'unlisted') {
                $map['scope'] = VisibilityScope::GROUP;
            }
        }

        // We can drop this insight already
        if ($map['scope'] === 'unlisted') {
            $map['scope'] = VisibilityScope::EVERYWHERE;
        }

        foreach ($cc as $target) {
            foreach ($get_targets($target) as $a) {
                $attention_targets[$a->getId()] = $a;
            }
        }

        // content and rendered
        $map['content'] = $text['content'];
        if (!\is_null($text['content_type'])) {
            $map['content_type'] = $text['content_type'];
        }
        $map['rendered'] = $text['rendered'];

        $obj = GSNote::create($map);
        DB::persist($obj);

        // Before anything that stores things, as it's mandatory
        Conversation::assignLocalConversation($obj, $reply_to);

        // Attachments
        $processed_attachments = [];
        foreach (\is_array($attachments = $type_note->get('attachment') ?? []) ? $attachments : [$attachments] as $attachment) {
            if ($attachment instanceof AbstractObject && \in_array($attachment->get('type'), ['Document', 'Image', 'Video', 'Audio'])) {
                $url = self::uris($attachment->get('url'))[0] ?? null;
                if (\is_null($url) || !Common::isValidHttpUrl($url)) {
                    continue;
                }
                // Retrieve media
                try {
                    $media = HTTPClient::get($url)->getContent();
                } catch (HttpClientException $e) {
                    Log::info("ActivityPub: Couldn't get the attachment {$url}: {$e->getMessage()}");
                    continue; // Better to have the note without it than not at all
                }
                // Ignore empty files
                if (!empty($media)) {
                    // Create an attachment for this
                    $temp_file = new TemporaryFile();
                    $temp_file->write($media);
                    $filesize      = $temp_file->getSize();
                    $max_file_size = Common::getUploadLimit();
                    if ($max_file_size < $filesize) {
                        throw new ClientException(_m('No file may be larger than {quota} bytes and the file you sent was {size} bytes. '
                            . 'Try to upload a smaller version.', ['quota' => $max_file_size, 'size' => $filesize], ));
                    }
                    Event::handle('EnforceUserFileQuota', [$filesize, $actor_id]);

                    $processed_attachments[] = [GSFile::storeFileAsAttachment($temp_file), $attachment->get('name')];
                }
            }
        }

        // Update replies cache
        if (!\is_null($reply_to)) {
            Cache::delete(GSNote::cacheKeys($reply_to)['replies-count']);
            if (Cache::exists(GSNote::cacheKeys($reply_to)['replies'])) {
                Cache::listPushRight(GSNote::cacheKeys($reply_to)['replies'], $obj);
            }
        }

        $mention_uris = [];
        foreach (\is_array($tags = $type_note->get('tag') ?? []) ? $tags : [$tags] as $ap_tag) {
            if (!$ap_tag instanceof AbstractObject) {
                continue;
            }
            switch ($ap_tag->get('type')) {
                case 'Mention':
                    try {
                        $mention_uris[] = $resource = $ap_tag->get('href');
                        $actor_targets  = $explorer->lookup($resource);
                        foreach ($actor_targets as $a) {
                            $attention_targets[$a->getId()] = $a;
                            $addressed[$a->getId()]         = $a->getId();
                        }
                    } catch (Exception $e) {
                        Log::debug('ActivityPub->Model->Note->fromJson->Mention->Explorer', [$e]);
                    }
                    break;
                case 'Hashtag':
                    $match         = ltrim($ap_tag->get('name'), '#');
                    $tag           = Tag::extract($match);
                    $canonical_tag = $ap_tag->get('canonical') ?? Tag::canonicalTag($tag, \is_null($lang_id = $obj->getLanguageId()) ? null : Language::getById($lang_id)->getLocale());
                    DB::persist(NoteTag::create([
                        'tag'           => $tag,
                        'canonical'     => $canonical_tag,
                        'note_id'       => $obj->getId(),
                        'use_canonical' => $ap_tag->get('canonical') ?? false,
                        'language_id'   => $lang_id                  ?? null,
                    ]));
                    break;
            }
        }

        // What's quoted is shown as such, so there's no need for a preview of the link to it
        $quote_uris = Quote::handle($obj, $type_note, $options['quote_depth'] ?? 0);

        Event::handle('ProcessNoteContent', [$obj, $obj->getContent() ?? '', $obj->getContentType(), $process_note_content_extra_args = ['TagProcessed' => true, 'ignoreLinks' => [...$mention_uris, ...$quote_uris]]]);

        foreach ($attention_targets as $target) {
            DB::persist(Attention::create(['object_type' => GSNote::schemaName(), 'object_id' => $obj->getId(), 'target_id' => $target->getId()]));
        }
        if (($followers_only = array_values(array_diff_key($via_followers, $addressed))) !== []) {
            self::$followers_only_targets[$obj->getId()] = $followers_only;
        }

        if ($processed_attachments !== []) {
            foreach ($processed_attachments as [$a, $fname]) {
                if (DB::count(ActorToAttachment::class, $args = ['attachment_id' => $a->getId(), 'actor_id' => $actor_id]) === 0) {
                    DB::persist(ActorToAttachment::create($args));
                }
                DB::persist(AttachmentToNote::create(['attachment_id' => $a->getId(), 'note_id' => $obj->getId(), 'title' => $fname]));
            }
        }

        $map = [
            'object_uri'  => $type_note->get('id'),
            'object_type' => 'note',
            'object_id'   => $obj->getId(),
            'created'     => new DateTime($type_note->get('published') ?? 'now'),
            'modified'    => new DateTime(),
        ];
        $ap_obj = new ActivitypubObject();
        foreach ($map as $prop => $val) {
            $set = Formatting::snakeCaseToCamelCase("set_{$prop}");
            $ap_obj->{$set}($val);
        }
        DB::persist($ap_obj);

        if (\is_null($reply_to) && \is_string($parent_uri = self::uris($type_note->get('inReplyTo'))[0] ?? null) && \strlen($parent_uri) <= 2000) {
            DB::persist(ActivitypubPendingReply::create(['note_id' => $obj->getId(), 'parent_uri' => $parent_uri]));
        }
        ActivitypubPendingReply::resolve($type_note->get('id'), $obj);
        Event::handle('ActivityPubCreateOrUpdateNote', [$type_note, $obj]);

        return $obj;
    }

    /**
     * Get a JSON
     *
     * @throws ClientException
     * @throws InvalidArgumentException
     * @throws ServerException
     */
    public static function toType(mixed $object): AbstractObject
    {
        if ($object::class !== GSNote::class) {
            throw new InvalidArgumentException('First argument type must be a Note.');
        }

        $attr = [
            '@context' => ActivityPub::$activity_streams_two_context,
            'type'     => $object->getScope() === VisibilityScope::MESSAGE ? 'ChatMessage' : (match ($object->getType()) {
                'note'    => 'Note',
                'article' => 'Article',
                'page'    => 'Page',
                default   => throw new Exception('Unsupported note type.')
            }),
            'id'           => $object->getUrl(),
            'url'          => $object->getUrl(),
            'published'    => $object->getCreated()->format(DateTimeInterface::RFC3339),
            'attributedTo' => $object->getActor()->getUri(Router::ABSOLUTE_URL),
            'name'         => $object->getTitle(),
            // Links to hashtags, for instance, are relative to this site
            'content'        => \is_null($rendered = $object->getRendered()) ? null : preg_replace('%(<[^>]*\s(?:href|src)=")/(?!/)%', '$1' . Router::url('root', type: Router::ABSOLUTE_URL), $rendered),
            'mediaType'      => 'text/html',
            'source'         => ['content' => $object->getContent(), 'mediaType' => $object->getContentType()],
            'attachment'     => [],
            'tag'            => [],
            'inReplyTo'      => \is_null($object->getReplyTo()) ? null : ActivityPub::getUriByObject(GSNote::getById($object->getReplyTo())),
            'inConversation' => $object->getConversationUri(),
        ];

        $attentions = $object->getAttentionTargets();
        // Target scope
        switch ($object->getScope()) {
            case VisibilityScope::EVERYWHERE:
                $attr['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
                $attr['cc'] = [];
                // Anyone can quote it, see FEP-044f
                $attr['interactionPolicy'] = ['canQuote' => ['automaticApproval' => ['https://www.w3.org/ns/activitystreams#Public']]];
                foreach ($attentions as $target) {
                    $attr['cc'][] = $target->getUri(Router::ABSOLUTE_URL);
                }
                break;
            case VisibilityScope::LOCAL:
                throw new ClientException('This note was not federated.', 403);
            case VisibilityScope::ADDRESSEE:
            case VisibilityScope::MESSAGE:
                $attr['to'] = [];
                foreach ($attentions as $target) {
                    $attr['to'][] = $target->getUri(Router::ABSOLUTE_URL);
                }
                $attr['cc'] = [];
                break;
            case VisibilityScope::GROUP:
                // Will have the group in the To coming from attentions
            case VisibilityScope::COLLECTION:
                // Since we don't support sending unlisted/followers-only
                // notices, arriving here means we're instead answering to that type
                // of posts. In this situation, it's safer to always send answers of type unlisted.
                $attr['to'] = [];
                $attr['cc'] = ['https://www.w3.org/ns/activitystreams#Public'];
                foreach ($attentions as $target) {
                    $attr['cc'][] = $target->getUri(Router::ABSOLUTE_URL);
                }
                break;
            default:
                Log::error('ActivityPub->Note->toJson: Found an unknown visibility scope.');
                throw new ServerException('Found an unknown visibility scope which cannot federate.');
        }

        // Mentions
        foreach ($object->getMentionTargets() as $mention) {
            $attr['tag'][] = [
                'type' => 'Mention',
                'href' => ($href = $mention->getUri()),
                'name' => $mention->isGroup() ? FreeNetwork::groupTagToName($mention->getNickname(), $href) : FreeNetwork::mentionTagToName($mention->getNickname(), $href),
            ];
            $attr['to'][] = $href;
        }

        // Hashtags
        foreach ($object->getTags() as $hashtag) {
            $attr['tag'][] = [
                'type'      => 'Hashtag',
                'href'      => $hashtag->getUrl(type: Router::ABSOLUTE_URL),
                'name'      => "#{$hashtag->getTag()}",
                'canonical' => $hashtag->getCanonical(),
            ];
        }

        // Attachments
        foreach ($object->getAttachments() as $attachment) {
            $attr['attachment'][] = [
                'type'      => 'Document',
                'mediaType' => $attachment->getMimetype(),
                'url'       => $attachment->getUrl(note: $object, type: Router::ABSOLUTE_URL),
                'name'      => DB::findOneBy(AttachmentToNote::class, ['attachment_id' => $attachment->getId(), 'note_id' => $object->getId()], return_null: true)?->getTitle(),
                'width'     => $attachment->getWidth(),
                'height'    => $attachment->getHeight(),
            ];
        }

        // Language. It can't be the default of the context too, as then `content` would be another value in that same
        // language, and Mastodon shows both when it normalises what has a signature
        if (!\is_null($locale = $object->getLanguageLocale()) && !\is_null($attr['content'])) {
            $attr['contentMap'] = [$locale => $attr['content']];
        }

        $type = self::jsonToType($attr);
        Event::handle('ActivityPubAddActivityStreamsTwoData', [$type->get('type'), &$type]);
        return $type;
    }
}
