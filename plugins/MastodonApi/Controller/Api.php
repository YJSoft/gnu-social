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

namespace Plugin\MastodonApi\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Entity\Actor;
use App\Util\Common;
use Doctrine\ORM\QueryBuilder;
use Plugin\MastodonApi\Util\ApiException;
use Plugin\MastodonApi\Util\Id;
use Plugin\OAuth2\OAuth2;
use Plugin\OAuth2\Util\Scopes;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks who's using the API and what they can do with it, and gives its methods what they need
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Api extends Controller
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT     = 40;

    /**
     * @var array<string, mixed>
     */
    private array $args = [];

    /**
     * @var array<string, array<string, string>> relation to parameters
     */
    private array $links = [];

    public function handle(Request $request): JsonResponse
    {
        $this->request = $request;
        $this->args    = $this->links = [];
        $token         = $request->attributes->get(OAuth2::TOKEN_ATTRIBUTE);
        $scope         = $request->attributes->get('_api_scope');
        if (\is_null($token) && (!\is_null($scope) || $request->headers->has('Authorization'))) {
            throw new ApiException('The access token is invalid', 401);
        }
        if (!\is_null($scope)) {
            $scopes = Scopes::split($token->getTokenScopes());
            if (array_filter(explode('|', $scope), fn (string $one) => Scopes::include($scopes, $one)) === []) {
                throw new ApiException('This action is outside the authorized scopes', 403);
            }
            if (\is_null(Common::user())) {
                throw new ApiException('This method requires an authenticated user', 422);
            }
        }

        $body = [];
        if ($request->getContent() !== '' && str_contains($request->headers->get('Content-Type') ?? '', 'json')) {
            $body = json_decode($request->getContent(), true);
            if (!\is_array($body)) {
                throw new ApiException('Error occurred while parsing request parameters', 400);
            }
        } elseif (\in_array($request->getMethod(), ['PUT', 'PATCH']) && str_starts_with($request->headers->get('Content-Type') ?? '', 'multipart/') && \function_exists('request_parse_body')) {
            [$body] = request_parse_body(); // PHP only does it by itself for POST
        }
        $this->args = [...$request->query->all(), ...$request->request->all(), ...$body, ...$request->attributes->get('_route_params')];

        $response = new JsonResponse($request->attributes->get('_api_handler')($this));
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($this->links !== []) { // @phpstan-ignore notIdentical.alwaysFalse (the handler may add them)
            $url   = $request->getSchemeAndHttpHost() . $request->getPathInfo();
            $query = array_diff_key($request->query->all(), array_flip(['max_id', 'min_id', 'since_id', 'offset']));
            $response->headers->set('Link', implode(', ', array_map(
                fn (string $rel, array $args) => "<{$url}?" . http_build_query([...$query, ...$args]) . ">; rel=\"{$rel}\"",
                array_keys($this->links),
                $this->links,
            )));
        }
        return $response;
    }

    public function getRequest(): Request
    {
        return $this->request;
    }

    public function actor(): ?Actor
    {
        return Common::actor();
    }

    public function has(string $name): bool
    {
        return \array_key_exists($name, $this->args);
    }

    public function text(string $name): ?string
    {
        $value = $this->args[$name] ?? null;
        return \is_scalar($value) && !\is_bool($value) ? (string) $value : null;
    }

    public function flag(string $name): bool
    {
        return filter_var($this->args[$name] ?? false, \FILTER_VALIDATE_BOOL);
    }

    /**
     * @return string[]
     */
    public function texts(string $name): array
    {
        $value = $this->args[$name] ?? [];
        return array_map(strval(...), array_values(array_filter(\is_array($value) ? $value : [$value], is_scalar(...))));
    }

    /**
     * @return array<string, mixed>
     */
    public function values(string $name): array
    {
        $value = $this->args[$name] ?? [];
        return \is_array($value) ? $value : [];
    }

    /**
     * @param class-string $class
     */
    public function find(string $class, string $name = 'id'): object
    {
        $id = $this->text($name)                                                       ?? '';
        return (ctype_digit($id) && \strlen($id) <= 19 ? Id::find($class, $id) : null) ?? throw ApiException::notFound();
    }

    public function limit(int $max = self::MAX_LIMIT): int
    {
        $limit = $this->text('limit');
        return min(max((int) ($limit ?? self::DEFAULT_LIMIT), 1), $max);
    }

    /**
     * The part of the results of a query that was asked for, newest first
     *
     * @param string $alias what it's being selected, which has to have an identifier (see Util\Id)
     */
    public function page(QueryBuilder $qb, string $alias): array
    {
        $limits = [];
        foreach (['max_id', 'since_id', 'min_id'] as $name) {
            $id = $this->text($name);
            if (!\is_null($id) && ctype_digit($id) && \strlen($id) <= 19) {
                $limits[$name] = $id;
            }
        }
        foreach ($limits as $name => $id) {
            $operator = $name === 'max_id' ? '<' : '>';
            $entity   = Id::find($qb->getRootEntities()[0], $id);
            $qb->setParameter("{$name}_date", Id::date($id));
            if (\is_null($entity)) {
                // It may have been deleted
                $qb->andWhere("{$alias}.created {$operator} :{$name}_date");
            } else {
                $qb->andWhere("{$alias}.created {$operator} :{$name}_date OR ({$alias}.created = :{$name}_date AND {$alias}.id {$operator} :{$name}_id)")
                    ->setParameter("{$name}_id", $entity->getId());
            }
        }
        // Those that follow min_id, instead of the newest ones
        $order = \array_key_exists('min_id', $limits) ? 'ASC' : 'DESC';
        $qb->resetDQLPart('orderBy');
        $result = $qb->orderBy("{$alias}.created", $order)->addOrderBy("{$alias}.id", $order)->setMaxResults($this->limit())->getQuery()->getResult();
        $result = $order === 'ASC' ? array_reverse($result) : $result;
        if ($result !== []) {
            $this->links = ['next' => ['max_id' => Id::of(end($result))], 'prev' => ['min_id' => Id::of($result[0])]];
        }
        return $result;
    }

    /**
     * The same, for what doesn't have an identifier
     */
    public function pageByOffset(QueryBuilder $qb): array
    {
        $offset = max((int) ($this->text('max_id') ?? $this->text('offset') ?? 0), 0);
        $result = $qb->setFirstResult(min($offset, 1_000_000))->setMaxResults($this->limit(80))->getQuery()->getResult();
        if (\count($result) === $this->limit(80)) {
            $this->links = ['next' => ['max_id' => (string) ($offset + \count($result))]];
        }
        return $result;
    }

    public static function queryBuilder(): QueryBuilder
    {
        return DB::createQueryBuilder();
    }
}
