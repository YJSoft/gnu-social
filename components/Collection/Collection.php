<?php

declare(strict_types = 1);

namespace Component\Collection;

use App\Core\DB;
use App\Core\Event;
use App\Core\Modules\Component;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\Common;
use App\Util\Formatting;
use Component\Collection\Util\Parser;
use Component\Notification\Entity\Attention;
use Component\Subscription\Entity\ActorSubscription;
use Doctrine\Common\Collections\Expr\Comparison;
use Doctrine\Common\Collections\Expr\Expression;
use Doctrine\Common\Collections\ExpressionBuilder;
use Doctrine\ORM\Query\QueryExpressionVisitor;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use EventResult;

class Collection extends Component
{
    /**
     * Perform a high level query on notes or actors
     *
     * Supports a variety of query terms and is used both in feeds and
     * in search. Uses query builders to allow for extension
     *
     * @param array<string, OrderByType> $note_order_by
     * @param array<string, OrderByType> $actor_order_by
     * @param null|int                   $per_page       0 for everything
     *
     * @return array{notes: Note[], actors: Actor[], has_more: bool}
     */
    public static function query(string $query, int $page, ?string $locale = null, ?Actor $actor = null, array $note_order_by = [], array $actor_order_by = [], ?int $per_page = null): array
    {
        $note_criteria  = null;
        $actor_criteria = null;
        if (!empty($query = trim($query))) {
            [$note_criteria, $actor_criteria] = Parser::parse($query, $locale, $actor);
        }

        $note_qb  = self::noteQueryBuilder($actor, $note_order_by);
        $actor_qb = DB::createQueryBuilder();
        $actor_qb->select('actor')->from(Actor::class, 'actor');
        Event::handle('CollectionQueryAddJoins', [&$note_qb, &$actor_qb, $note_criteria, $actor_criteria]);

        foreach ($actor_order_by ?: ['actor.created' => 'DESC', 'actor.id' => 'DESC'] as $field => $order) {
            $actor_qb->addOrderBy($field, $order);
        }

        $notes       = [];
        $actors      = [];
        $more_notes  = false;
        $more_actors = false;
        if (!\is_null($note_criteria)) {
            self::addExpression($note_qb, $note_criteria);
            [$notes, $more_notes] = self::fetchPage($note_qb, $page, $per_page);
        }

        if (!\is_null($actor_criteria)) {
            self::addExpression($actor_qb, $actor_criteria);
            [$actors, $more_actors] = self::fetchPage($actor_qb, $page, $per_page);
        }

        // N.B.: Scope is also enforced at FeedController level
        return ['notes' => $notes, 'actors' => $actors, 'has_more' => $more_notes || $more_actors];
    }

    /**
     * Base of every list of notes: aliased as `note`, sorted, and only those $actor may see. This is done
     * here, and not only after fetching them, so there's the same number of notes in each page
     *
     * @param array<string, OrderByType> $order_by
     * @param null|Actor                 $in       The group the notes are going to be shown in, if any
     */
    public static function noteQueryBuilder(?Actor $actor, array $order_by = [], ?Actor $in = null): QueryBuilder
    {
        $qb = DB::createQueryBuilder();
        $qb->select('note')->from(Note::class, 'note');

        $scopes = [VisibilityScope::EVERYWHERE->value, VisibilityScope::LOCAL->value];
        if (!\is_null($in)) {
            $scopes[] = VisibilityScope::GROUP->value;
        }
        $visible = 'note.scope IN (' . implode(', ', $scopes) . ')';
        if (!\is_null($actor)) {
            $visible .= ' OR note.actor_id = :visible_to OR note.id IN (SELECT visible_attention.object_id FROM ' . Attention::class
                . " visible_attention WHERE visible_attention.object_type = 'note' AND visible_attention.target_id = :visible_to)";
            $qb->setParameter('visible_to', $actor->getId());
        }
        $qb->andWhere($visible);

        foreach ($order_by ?: ['note.created' => 'DESC', 'note.id' => 'DESC'] as $field => $order) {
            $qb->addOrderBy($field, $order);
        }
        Event::handle('CollectionFilterNotes', [$qb]);
        return $qb;
    }

    /**
     * @return array{mixed[], bool} the entities in the page and whether there are more after it
     */
    public static function fetchPage(QueryBuilder $qb, int $page = 1, ?int $per_page = null): array
    {
        $per_page ??= Common::config('feeds', 'entries_per_page');
        self::removeUnusedJoins($qb);
        if ($per_page > 0) {
            $qb->setFirstResult($per_page * (max($page, 1) - 1))->setMaxResults($per_page + 1);
        }
        // Joins may result in many rows for the same entity, so they can't be counted directly
        $results = $qb->getDQLPart('join') === [] ? $qb->getQuery()->getResult() : iterator_to_array(new Paginator($qb), preserve_keys: false);
        if ($per_page <= 0) {
            return [$results, false];
        }
        return [\array_slice($results, 0, $per_page), \count($results) > $per_page];
    }

    /**
     * Every component adds what it may need, but having to go through all of it would be too slow
     */
    private static function removeUnusedJoins(QueryBuilder $qb): void
    {
        $used  = implode(' ', [$qb->getDQLPart('where'), ...$qb->getDQLPart('orderBy')]);
        $joins = [];
        foreach ($qb->getDQLPart('join') as $root => $root_joins) {
            foreach (array_reverse($root_joins) as $join) { // They can only refer to previous ones
                if ($join->getJoinType() !== Expr\Join::LEFT_JOIN || preg_match('/\b' . $join->getAlias() . '\b/', $used) === 1) {
                    $used .= ' ' . $join->getCondition();
                    $joins[$root] = [$join, ...$joins[$root] ?? []];
                }
            }
        }
        $qb->resetDQLPart('join');
        if ($joins !== []) {
            $qb->add('join', $joins);
        }
    }

    /**
     * Same as QueryBuilder::addCriteria, but text comparisons aren't case sensitive
     */
    private static function addExpression(QueryBuilder $qb, Expression $expression): void
    {
        $visitor = new class($qb->getAllAliases()) extends QueryExpressionVisitor {
            public function walkComparison(Comparison $comparison): mixed
            {
                $expr = parent::walkComparison($comparison);
                if (\in_array($comparison->getOperator(), [Comparison::CONTAINS, Comparison::STARTS_WITH, Comparison::ENDS_WITH]) && $expr instanceof Expr\Comparison) {
                    return new Expr\Comparison("LOWER({$expr->getLeftExpr()})", $expr->getOperator(), "LOWER({$expr->getRightExpr()})");
                }
                return $expr;
            }
        };
        $qb->andWhere($visitor->dispatch($expression));
        foreach ($visitor->getParameters() as $parameter) {
            $qb->getParameters()->add($parameter);
        }
    }

    public function onCollectionQueryAddJoins(QueryBuilder &$note_qb, QueryBuilder &$actor_qb): EventResult
    {
        $note_aliases = $note_qb->getAllAliases();
        if (!\in_array('subscription', $note_aliases)) {
            $note_qb->leftJoin(ActorSubscription::class, 'subscription', Expr\Join::WITH, 'note.actor_id = subscription.subscribed_id');
        }
        if (!\in_array('note_actor', $note_aliases)) {
            $note_qb->leftJoin(Actor::class, 'note_actor', Expr\Join::WITH, 'note.actor_id = note_actor.id');
        }
        return Event::next;
    }

    /**
     * Convert $term to $note_expr and $actor_expr, search criteria. Handles searching for text
     * notes, for different types of actors and for the content of text notes
     *
     * @param mixed $note_expr
     * @param mixed $actor_expr
     */
    public function onCollectionQueryCreateExpression(ExpressionBuilder $eb, string $term, ?string $locale, ?Actor $actor, &$note_expr, &$actor_expr): EventResult
    {
        if (str_contains($term, ':')) {
            $term = explode(':', $term);
            if (Formatting::startsWith($term[0], 'note')) {
                switch ($term[0]) {
                    case 'notes-all':
                        $note_expr = $eb->neq('note.created', null);
                        break;
                    case 'note-local':
                        $note_expr = $eb->eq('note.is_local', filter_var($term[1], \FILTER_VALIDATE_BOOLEAN));
                        break;
                    case 'note-types':
                    case 'notes-include':
                    case 'note-filter':
                        if (\is_null($note_expr)) {
                            $note_expr = [];
                        }
                        if (array_intersect(explode(',', $term[1]), ['text', 'words']) !== []) {
                            $note_expr[] = $eb->neq('note.content', null);
                        }
                        break;
                    case 'note-conversation':
                        $note_expr = $eb->eq('note.conversation_id', (int) trim($term[1]));
                        break;
                    case 'note-from':
                    case 'notes-from':
                        if (\is_null($actor)) {
                            break;
                        }
                        $subscribed_expr = $eb->eq('subscription.subscriber_id', $actor->getId());
                        $type_consts     = [];
                        if ($term[1] === 'subscribed') {
                            $type_consts = null;
                        }
                        foreach (explode(',', $term[1]) as $from) {
                            if (str_starts_with($from, 'subscribed-')) {
                                [, $type] = explode('-', $from);
                                if (\in_array($type, ['actor', 'actors'])) {
                                    $type_consts = null;
                                } else {
                                    $type_consts[] = \constant(Actor::class . '::' . mb_strtoupper($type === 'organisation' ? 'group' : $type));
                                }
                            }
                        }
                        if (\is_null($type_consts)) {
                            $note_expr = $subscribed_expr;
                        } elseif (!empty($type_consts)) {
                            $note_expr = $eb->andX($subscribed_expr, $eb->in('note_actor.type', $type_consts));
                        }
                        break;
                }
            } elseif (Formatting::startsWith($term[0], 'actor')) {
                switch ($term[0]) {
                    case 'actor-types':
                    case 'actors-include':
                    case 'actor-filter':
                        if (\is_null($actor_expr)) {
                            $actor_expr = [];
                        }
                        foreach (
                            [
                                Actor::PERSON => ['person', 'people'],
                                Actor::GROUP  => ['group', 'groups', 'org', 'orgs', 'organisation', 'organisations', 'organization', 'organizations'],
                                Actor::BOT    => ['bot', 'bots'],
                            ] as $type => $match) {
                            if (array_intersect(explode(',', $term[1]), $match) !== []) {
                                $actor_expr[] = $eb->eq('actor.type', $type);
                            }
                        }
                        break;
                    case 'actor-local':
                        $actor_expr = $eb->eq('actor.is_local', filter_var($term[1], \FILTER_VALIDATE_BOOLEAN));
                        break;
                }
            }
        } elseif ($term !== '') {
            $note_expr  = $eb->contains('note.content', $term);
            $actor_expr = $eb->orX($eb->contains('actor.nickname', $term), $eb->contains('actor.fullname', $term));
        }
        return Event::next;
    }
}
