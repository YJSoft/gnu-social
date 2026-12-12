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

use App\Entity\Actor as GSActor;

use Plugin\ActivityPub\Entity\ActivitypubPendingReply;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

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
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Model;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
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
        $handleInReplyTo = function (AbstractObject|string $type_note): ?int {
            try {
                $parent_note = \is_null($type_note->get('inReplyTo')) ? null : ActivityPub::getObjectByUri($type_note->get('inReplyTo'), try_online: true);
                if ($parent_note instanceof GSNote) {
                    return $parent_note->getId();
                } elseif ($parent_note instanceof Type\AbstractObject && $parent_note->get('type') === 'Note') {
                    return self::fromJson($parent_note)->getId();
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
        if (!ActivityPub::sameAuthority($type_note->get('id'), $type_note->get('attributedTo'))) {
            throw new Exception('The author of this note has no authority over its id.');
        }
        $actor_id  = null;
        $actor     = null;
        $to        = $type_note->has('to') ? (\is_string($type_note->get('to')) ? [$type_note->get('to')] : $type_note->get('to')) : [];
        $cc        = $type_note->has('cc') ? (\is_string($type_note->get('cc')) ? [$type_note->get('cc')] : $type_note->get('cc')) : [];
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

        // Figure the locale of the note when possible
        $locale = null;
        if ($type_note->has('@context') && \is_array($type_note->get('@context'))) {
            $locale = array_column($type_note->get('@context'), '@language');
            if ($locale !== []) {
                $locale = $locale[0];
                if ($locale === 'und') {
                    $locale = null;
                }
            } else {
                $locale = null;
            }
        }

        // Figure out the title of the note;
        // try 'name' first (GS), then 'summary' (Mastodon/GtS/Pleroma)
        $title = null;
        if ($type_note->has('name') && !empty($type_note->get('name'))) {
            $title = $type_note->get('name');
        } else if ($type_note->has('summary') && !empty($type_note->get('summary'))) {
            $title = $type_note->get('summary');
        }

        $map = [
            'is_local'    => false,
            'created'     => new DateTime($type_note->get('published') ?? 'now'),
            'title'       => $title,
            'language_id' => \is_null($locale) ? null : Language::getByLocale($locale)->getId(),
            'url'         => $type_note->get('url') ?? $type_note->get('id'),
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
        if (\in_array('https://www.w3.org/ns/activitystreams#Public', $to)) {
            // Public: Visible for all, shown in public feeds
            $map['scope'] = VisibilityScope::EVERYWHERE;
        } elseif (\in_array('https://www.w3.org/ns/activitystreams#Public', $cc)) {
            // Unlisted: Visible for all but not shown in public feeds
            // It isn't the note that dictates what feed is shown in but the feed, it only dictates who can access it.
            $map['scope'] = 'unlisted';
        } else {
            // Either Followers-only or Direct
            if ($type_note->get('type') === 'ChatMessage' // Is DM explicitly?
                || ($type_note->get('cc') === [])) { // Only has TO targets
                $map['scope'] = VisibilityScope::MESSAGE;
            } else { // Then is collection
                $map['scope'] = VisibilityScope::COLLECTION;
            }
        }

        $explorer = new Explorer();

        // Who the given target refers to
        $get_targets = function (string $target) use ($explorer): array {
            if (\in_array($target, ActivityPub::PUBLIC_TO)) {
                return [];
            }
            try {
                if (preg_match('#^(.+)/(?:followers|subscribers)/?$#', $target, $matches) === 1) {
                    // We only care about the ones here, which we know better than anyone, so don't go through the whole list
                    $followed = Explorer::getOneFromUri($matches[1], try_online: false);
                    return array_filter($followed->getSubscribers(), fn (GSActor $subscriber) => $subscriber->getIsLocal() && $subscriber->getId() !== $followed->getId());
                }
                return $explorer->lookup($target);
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
        $map['content']      = $type_note->get('content') ?? null;
        $map['content_type'] = \is_null($map['content']) ? null : 'text/html';
        $map['rendered']     = \is_null($map['content']) ? null : HTML::sanitize($map['content']);
        if ($type_note->has('source') && !empty($type_note->get('source'))) {
            $map['content_type'] = $type_note->get('source')['mediaType'] ?? null;
            $map['content']      = $type_note->get('source')['content'];
            if (\is_null($map['rendered'])) {
                // It doesn't have the content pre-rendered, we can render it ourselves then
                Event::handle('RenderNoteContent', [$map['content'], $map['content_type'], &$map['rendered'], $actor, $locale, /*&$mentions = */ []]);
            }
        }

        $obj = GSNote::create($map);
        DB::persist($obj);

        // Attachments
        $processed_attachments = [];
        foreach ($type_note->get('attachment') ?? [] as $attachment) {
            if ($attachment->get('type') === 'Document') {
                // Retrieve media
                try {
                    $media = HTTPClient::get($attachment->get('url'))->getContent();
                } catch (HttpClientException $e) {
                    Log::info("ActivityPub: Couldn't get the attachment {$attachment->get('url')}: {$e->getMessage()}");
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

        // Assign conversation to this note
        Conversation::assignLocalConversation($obj, $reply_to);

        // Update replies cache
        if (!\is_null($reply_to)) {
            Cache::delete(GSNote::cacheKeys($reply_to)['replies-count']);
            if (Cache::exists(GSNote::cacheKeys($reply_to)['replies'])) {
                Cache::listPushRight(GSNote::cacheKeys($reply_to)['replies'], $obj);
            }
        }

        $mention_uris = [];
        foreach ($type_note->get('tag') ?? [] as $ap_tag) {
            switch ($ap_tag->get('type')) {
                case 'Mention':
                    try {
                        $mention_uris[] = $resource = $ap_tag->get('href');
                        $actor_targets  = $explorer->lookup($resource);
                        foreach ($actor_targets as $a) {
                            $attention_targets[$a->getId()] = $a;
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
                        'language_id'   => $lang_id ?? null,
                    ]));
                    break;
            }
        }

        Event::handle('ProcessNoteContent', [$obj, $obj->getContent(), $obj->getContentType(), $process_note_content_extra_args = ['TagProcessed' => true, 'ignoreLinks' => $mention_uris]]);

        foreach ($attention_targets as $target) {
            DB::persist(Attention::create(['object_type' => GSNote::schemaName(), 'object_id' => $obj->getId(), 'target_id' => $target->getId()]));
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

        if (\is_null($reply_to) && \is_string($parent_uri = $type_note->get('inReplyTo')) && $parent_uri !== '' && \strlen($parent_uri) <= 2000) {
            DB::persist(ActivitypubPendingReply::create(['note_id' => $obj->getId(), 'parent_uri' => $parent_uri]));
        }
        ActivitypubPendingReply::resolve($type_note->get('id'), $obj);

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
            '@context'    => ActivityPub::$activity_streams_two_context,
            'type'        => $object->getScope() === VisibilityScope::MESSAGE ? 'ChatMessage' : (match ($object->getType()) {
                'note'    => 'Note',
                'article' => 'Article',
                'page'    => 'Page',
                default   => throw new Exception('Unsupported note type.')
            }),
            'id'             => $object->getUrl(),
            'url'            => $object->getUrl(),
            'published'      => $object->getCreated()->format(DateTimeInterface::RFC3339),
            'attributedTo'   => $object->getActor()->getUri(Router::ABSOLUTE_URL),
            'name'           => $object->getTitle(),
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
                foreach ($attentions as $target) {
                    if ($object->getScope() === VisibilityScope::GROUP && $target->isGroup()) {
                        $attr['to'][] = $target->getUri(Router::ABSOLUTE_URL);
                    } else {
                        $attr['cc'][] = $target->getUri(Router::ABSOLUTE_URL);
                    }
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
                    if ($object->getScope() === VisibilityScope::GROUP && $target->isGroup()) {
                        $attr['to'][] = $target->getUri(Router::ABSOLUTE_URL);
                    } else {
                        $attr['cc'][] = $target->getUri(Router::ABSOLUTE_URL);
                    }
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

        // Language
        $attr['@context'][] = ['@language' => $object->getLanguageLocale() ?? 'und'];

        $type = self::jsonToType($attr);
        Event::handle('ActivityPubAddActivityStreamsTwoData', [$type->get('type'), &$type]);
        return $type;
    }
}
