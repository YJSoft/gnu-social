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

namespace Plugin\CustomEmoji;

use ActivityPhp\Type\AbstractObject;
use App\Core\Event;
use function App\Core\I18n\_m;
use App\Core\Modules\Plugin;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Formatting;
use EventResult;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubActor;
use Plugin\ActivityPub\Util\Model;
use Plugin\CustomEmoji\Controller as C;
use Plugin\CustomEmoji\Entity\CustomEmoji as Emoji;
use Plugin\CustomEmoji\Util\Emojis;
use Symfony\Component\HttpFoundation\Request;

/**
 * Images that are used by writing their name between colons, both ours and those of other servers
 *
 * The text is stored as it was written, and they're only replaced when it's shown
 *
 * @package  GNUsocial
 * @category Plugin
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class CustomEmoji extends Plugin
{
    /**
     * Those in which we have the names of the standard ones, see bin/build_emojis.mjs
     */
    private const LANGUAGES = ['en', 'ko'];

    public static function version(): string
    {
        return '1.0.0';
    }

    public function onAddRoute(Router $r): EventResult
    {
        $r->connect('custom_emoji', '/emoji/{filename<[0-9a-f]{64}>}', [C\Image::class, 'show']);
        $r->connect('custom_emoji_manage', '/admin/emojis', [C\Manage::class, 'manage']);
        return Event::next;
    }

    /**
     * @param array<array{title: string, desc: string, url: string}> $links
     */
    public function onPopulateAdminLinks(array &$links): EventResult
    {
        $links[] = ['title' => _m('Custom emojis'), 'desc' => _m('Add images that can be used in notes and names'), 'url' => Router::url('custom_emoji_manage')];
        return Event::next;
    }

    // Showing them

    public function onFormatText(string &$html, Actor|Note $of): EventResult
    {
        $html = Emojis::render($html, $of);
        return Event::next;
    }

    public function onEndShowStyles(array &$styles, string $route): EventResult
    {
        $styles[] = 'plugins/CustomEmoji/assets/css/custom-emoji.css';
        return Event::next;
    }

    public function onAppendComposerToolbar(Request $request, array &$result): EventResult
    {
        $categories = [];
        foreach (Emoji::getLocal() as $emoji) {
            $categories[$emoji->getCategory() ?? ''][] = $emoji;
        }
        $language = \in_array($language = mb_substr($request->getLocale(), 0, 2), self::LANGUAGES) ? $language : 'en';
        $path     = "plugins/CustomEmoji/assets/data/{$language}.json";
        $result[] = Formatting::twigRenderFile('custom_emoji/picker.html.twig', [
            'categories' => $categories,
            'emojis_url' => "/{$path}?v=" . filemtime(PUBLICDIR . "/{$path}"),
        ]);
        return Event::next;
    }

    public function onAppendToHead(Request $request, array &$result): EventResult
    {
        if (!\is_null(Common::user())) {
            $path     = 'plugins/CustomEmoji/assets/js/picker.js';
            $result[] = "<script src=\"/{$path}?v=" . filemtime(PUBLICDIR . "/{$path}") . '" defer></script>';
        }
        return Event::next;
    }

    // Other servers

    public function onActivityStreamsTwoContext(array &$activity_streams_two_context): EventResult
    {
        $activity_streams_two_context[] = ['toot' => 'http://joinmastodon.org/ns#'];
        $activity_streams_two_context[] = ['Emoji' => 'toot:Emoji'];
        return Event::next;
    }

    /**
     * Say what the ones that we use are
     */
    public function onActivityPubAddActivityStreamsTwoData(string $type_name, AbstractObject &$type): EventResult
    {
        $is_actor = \in_array($type_name, Model\Actor::$_gs_actor_type_to_as2_actor_type) || $type_name === 'Organization';
        if ((!$is_actor && !\in_array($type_name, Model\Note::SUPPORTED_TYPES))
            || !ActivityPub::sameAuthority($type->get('id'), Router::url('root', type: Router::ABSOLUTE_URL))) {
            return Event::next;
        }
        $texts  = array_map(fn (string $property) => $type->has($property) && \is_string($text = $type->get($property)) ? $text : null, ['name', 'summary', 'content']);
        $emojis = Emojis::find(Emoji::LOCAL, ...$texts);
        if ($emojis !== []) {
            $tags = $type->has('tag') ? $type->get('tag') : null;
            $type->set('tag', [...(\is_array($tags) ? $tags : []), ...Emojis::toTags($emojis)]);
        }
        return Event::next;
    }

    public function onActivityPubCreateOrUpdateNote(AbstractObject $object, Note $note): EventResult
    {
        Emojis::import(Emojis::host($note->getActor()), $object);
        return Event::next;
    }

    public function onActivityPubCreateOrUpdateActor(AbstractObject $object, Actor &$actor, ActivitypubActor &$ap_actor): EventResult
    {
        Emojis::import(Emojis::hostOf($ap_actor->getUri()), $object);
        return Event::next;
    }
}
