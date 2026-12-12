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

namespace Component\Collection\Util;

use App\Core\Event;
use App\Entity\Actor;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Expr\CompositeExpression;
use Doctrine\Common\Collections\Expr\Expression;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Parser for the queries used in feeds and in search
 *
 *  - Terms are either text or `name:value`
 *  - `AND`, `&` or just a space: match everything
 *  - `OR` or `|`: match either side, has lower precedence
 *  - `"quoted text"`: search for exactly that, instead of for each of the words
 *  - Parentheses for grouping
 *
 * It's never an error, anything invalid (e.g. unbalanced parentheses) is ignored
 *
 * @phpstan-type Expressions array{?Expression, ?Expression}
 */
#[Exclude] // Not a service
class Parser
{
    private const TOKEN_REGEX = '/
            \s*(?:
                (?<open>\()
                | (?<close>\))
                | (?<or>\||OR(?=[\s(]))
                | (?<and>&|AND(?=[\s(]))
                | (?<term>(?:"[^"]*"?|[^\s()|&"])+)
            )
        /xu';

    /**
     * @var array<array{string, string}> type and value
     */
    private array $tokens = [];
    private int $position = 0;

    private function __construct(string $input, private ?string $locale, private ?Actor $actor)
    {
        preg_match_all(self::TOKEN_REGEX, $input, $matches, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            foreach (['open', 'close', 'or', 'and', 'term'] as $type) {
                if (!\is_null($match[$type] ?? null)) {
                    $this->tokens[] = [$type, $match[$type]];
                    break;
                }
            }
        }
    }

    /**
     * Parse $input string into Doctrine expressions, one for the notes and another for the actors. Null if there
     * are no conditions for either, in which case nothing should be returned
     *
     * @return Expressions
     */
    public static function parse(string $input, ?string $locale = null, ?Actor $actor = null): array
    {
        $parser = new self($input, $locale, $actor);
        $result = [];
        while (!\is_null($parser->peek())) {
            $result[] = $parser->parseOr();
            $parser->next(); // Extraneous closing parenthesis
        }
        return self::combine(CompositeExpression::TYPE_AND, $result);
    }

    /**
     * @phpstan-impure
     */
    private function peek(): ?string
    {
        return $this->tokens[$this->position][0] ?? null;
    }

    /**
     * @phpstan-impure
     */
    private function next(): ?string
    {
        return $this->tokens[$this->position++][1] ?? null;
    }

    /**
     * @return Expressions
     */
    private function parseOr(): array
    {
        $parts = [$this->parseAnd()];
        while ($this->peek() === 'or') {
            $this->next();
            $parts[] = $this->parseAnd();
        }
        return self::combine(CompositeExpression::TYPE_OR, $parts);
    }

    /**
     * @return Expressions
     */
    private function parseAnd(): array
    {
        $parts = [];
        while (true) {
            switch ($this->peek()) {
                case 'and':
                    $this->next();
                    break;
                case 'term':
                    $parts[] = $this->parseTerm($this->next());
                    break;
                case 'open':
                    $this->next();
                    $parts[] = $this->parseOr();
                    if ($this->peek() === 'close') {
                        $this->next();
                    }
                    break;
                default:
                    return self::combine(CompositeExpression::TYPE_AND, $parts);
            }
        }
    }

    /**
     * @return Expressions
     */
    private function parseTerm(string $term): array
    {
        $term = str_replace('"', '', $term);
        $eb   = Criteria::expr();
        /** @var null|Expression|Expression[] $note_res */
        $note_res = null;
        /** @var null|Expression|Expression[] $actor_res */
        $actor_res = null;
        Event::handle('CollectionQueryCreateExpression', [$eb, $term, $this->locale, $this->actor, &$note_res, &$actor_res]);
        // It's okay if no one claimed responsibility for the term. Arrays are alternatives
        return array_map(
            fn ($res) => match (true) {
                empty($res)     => null, // @phpstan-ignore-line
                \is_array($res) => \count($res) === 1 ? $res[0] : new CompositeExpression(CompositeExpression::TYPE_OR, $res),
                default         => $res,
            },
            [$note_res, $actor_res],
        );
    }

    /**
     * @param Expressions[] $parts
     *
     * @return Expressions
     */
    private static function combine(string $type, array $parts): array
    {
        return array_map(
            function (int $i) use ($type, $parts) {
                $expressions = array_values(array_filter(array_column($parts, $i)));
                return match (\count($expressions)) {
                    0       => null,
                    1       => $expressions[0],
                    default => new CompositeExpression($type, $expressions),
                };
            },
            [0, 1],
        );
    }
}
