<?php

declare(strict_types = 1);
/**
 * StatusNet - the distributed open-source microblogging tool
 * Copyright (C) 2010, StatusNet, Inc.
 *
 * Parse HTTP response for interesting Link: headers
 *
 * PHP version 5
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @category  Discovery
 * @package   StatusNet
 *
 * @author    James Walker <james@status.net>
 * @copyright 2010 StatusNet, Inc.
 * @license   http://www.fsf.org/licensing/licenses/agpl-3.0.html AGPL 3.0
 *
 * @see      http://status.net/
 */

namespace Component\FreeNetwork\Util;

use InvalidArgumentException;

/**
 * Class to represent Link: headers in an HTTP response
 *
 * Since these are a fairly important part of Hammer-stack discovery, they're
 * reified and implemented here.
 *
 * @category  Discovery
 * @package   StatusNet
 *
 * @author    James Walker <james@status.net>
 * @copyright 2010 StatusNet, Inc.
 * @license   http://www.fsf.org/licensing/licenses/agpl-3.0.html AGPL 3.0
 *
 * @see      http://status.net/
 * @see       Discovery
 */
class LinkHeader
{
    public string $href;
    public string $rel   = '';
    public ?string $type = null;
    /** @var array<string, string> all the parameters, with lower case names */
    public array $params = [];

    /**
     * Initialize from a string with a single link
     *
     * @param string $str Link: header value
     *
     * @throws InvalidArgumentException if it's not valid
     */
    public function __construct(string $str = '')
    {
        if (preg_match('/^\s*<([^>]*)>/', $str, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid Link header: {$str}");
        }
        $this->href = trim($matches[1]);

        preg_match_all('/;\s*([^\s=;,"]+)\s*(?:=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s;,"]*)))?/', substr($str, \strlen($matches[0])), $params, \PREG_SET_ORDER);
        foreach ($params as $param) {
            $name = strtolower($param[1]);
            // As per RFC 8288, only the first one counts if they're repeated
            $this->params[$name] ??= isset($param[3]) ? $param[3] : stripslashes($param[2] ?? '');
        }
        $this->rel  = trim($this->params['rel'] ?? '');
        $this->type = $this->params['type'] ?? null;
    }

    /**
     * Get all the links in the headers, each of which can have many
     *
     * @param string|string[] $headers
     *
     * @return self[]
     */
    public static function parse(array|string $headers): array
    {
        $links = [];
        foreach ((array) $headers as $header) {
            preg_match_all('/<[^>]*>(?:[^,"]|"(?:[^"\\\\]|\\\\.)*")*/', $header, $matches);
            foreach ($matches[0] as $link) {
                $links[] = new self($link);
            }
        }
        return $links;
    }
}
