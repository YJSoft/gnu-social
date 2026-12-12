<?php

declare(strict_types = 1);

namespace Component\Collection\Util\Controller;

use App\Core\Controller;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use Doctrine\ORM\Query\Expr\Join;
use Component\Collection\Collection as CollectionComponent;

/**
 * @template T
 */
abstract class Collection extends Controller
{
    /** @var null|array{page: int, has_more: bool} Used by the templates */
    protected ?array $pagination = null;

    /**
     * @param array<string, OrderByType> $note_order_by
     * @param array<string, OrderByType> $actor_order_by
     *
     * @return array{notes: Note[], actors: Actor[], has_more: bool}
     */
    public function query(string $query, ?string $locale = null, ?Actor $actor = null, array $note_order_by = [], array $actor_order_by = [], ?int $per_page = null): array
    {
        $actor  ??= Common::actor();
        $locale ??= Common::currentLanguage()->getLocale();
        $page             = $this->getPage();
        $data             = CollectionComponent::query($query, $page, $locale, $actor, $note_order_by, $actor_order_by, $per_page);
        $this->pagination = ['page' => $page, 'has_more' => $data['has_more']];
        return $data;
    }

    /**
     * For what can't be expressed with the query language, get the current page of the notes that match $where, in DQL
     *
     * @param string                                                     $where    What the notes, aliased as `note`, have to match
     * @param array<string, mixed>                                       $args     Parameters
     * @param array{class-string, string, string}                        $join     Class, alias and condition
     * @param array<string, OrderByType>                                 $order_by
     * @param null|Actor                                                 $in       Group the notes are going to be shown in
     *
     * @return Note[]
     */
    protected function queryNotes(string $where, array $args = [], ?array $join = null, array $order_by = [], ?Actor $in = null): array
    {
        $qb = CollectionComponent::noteQueryBuilder(Common::actor(), $order_by, $in);
        if (!\is_null($join)) {
            $qb->innerJoin($join[0], $join[1], Join::WITH, $join[2]);
        }
        $qb->andWhere($where);
        foreach ($args as $name => $value) {
            $qb->setParameter($name, $value);
        }
        $page               = $this->getPage();
        [$notes, $has_more] = CollectionComponent::fetchPage($qb, $page);
        $this->pagination   = ['page' => $page, 'has_more' => $has_more];
        return $notes;
    }

    protected function getPage(): int
    {
        return max($this->int('page') ?? 1, 1);
    }
}
