<?php

declare(strict_types = 1);

namespace Component\Tag\Controller;

use function App\Core\I18n\_m;
use function App\Core\I18n\_m_list;
use App\Entity\Note;
use Component\Collection\Util\Controller\FeedController;
use Component\Language\Entity\Language;
use Component\Tag\Entity\NoteTag;
use Component\Tag\Tag as CompTag;

/**
 * Feeds with the notes that have some tag. Query parameters:
 *  - `locale`: only the notes whose tag is in this language
 *  - `canonical`: also the notes with any other tag that has the same canonical representation
 *
 * @extends FeedController<Note>
 */
class Tag extends FeedController
{
    /**
     * @param string[] $tags
     *
     * @return ControllerResultType
     */
    private function process(array $tags, string $title): array
    {
        $locale    = $this->string('locale');
        $canonical = $this->bool('canonical') ?? false;

        if ($canonical) {
            $tags = array_map(fn (string $tag) => CompTag::canonicalTag($tag, $locale), $tags);
        }
        $where = 'note_tag.' . ($canonical ? 'canonical' : 'tag') . ' IN (:tags)';
        $args  = ['tags' => $tags];
        if (!\is_null($locale)) {
            $where .= ' AND note_tag.language_id = :language_id';
            $args['language_id'] = Language::getByLocale($locale)->getId();
        }

        return [
            '_template'  => 'note_tag_feed.html.twig',
            'page_title' => $title,
            'locale'     => $locale,
            'canonical'  => $canonical,
            'notes'      => $this->queryNotes('note.id IN (SELECT note_tag.note_id FROM ' . NoteTag::class . " note_tag WHERE {$where})", $args),
        ];
    }

    /**
     * @return ControllerResultType
     */
    public function single_note_tag(string $tag): array
    {
        return $this->process([$tag], title: _m('Notes with tag: {tag}', ['{tag}' => $tag]));
    }

    /**
     * @return ControllerResultType
     */
    public function multi_note_tags(string $tags): array
    {
        $tags = array_values(array_unique(array_filter(explode(',', $tags), fn (string $t) => $t !== '')));
        return $this->process($tags, title: _m('Notes with any of the tags: {tags}', ['{tags}' => \count($tags) <= 5 ? _m_list($tags) : implode(', ', $tags)]));
    }
}
