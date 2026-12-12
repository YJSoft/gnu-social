<?php

declare(strict_types = 1);

namespace Component\FreeNetwork\Util\LrddMethod;

use App\Core\Log;
use Component\FreeNetwork\Util\LinkHeader;
use Component\FreeNetwork\Util\LrddMethod;
use Exception;
use XRD\Element\Link as XRDLink;

/**
 * Implementation of discovery using HTTP Link header
 *
 * Discovers XRD file for a user by fetching the URL and reading any
 * Link: headers in the HTTP response.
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
class LrddMethodLinkHeader extends LrddMethod
{
    /**
     * For HTTP IDs fetch the URL and look for Link headers.
     *
     * @todo fail out of WebFinger URIs faster
     *
     * @param mixed $uri
     */
    public function discover($uri)
    {
        $response = self::fetchUrl($uri, 'head');

        $link_header = $response->getHeaders()['link'] ?? [];
        if (empty($link_header)) {
            throw new Exception('No Link header found');
        }
        Log::debug('LRDD LinkHeader found: ' . var_export($link_header, true));

        return self::parseHeader($link_header);
    }

    /**
     * Given a string or array of headers, returns the links in them, one for each relation
     *
     * @param array|string $header string or array of strings for headers
     *
     * @return XRDLink[]
     */
    protected static function parseHeader($header)
    {
        $links = [];
        foreach (LinkHeader::parse($header) as $link) {
            foreach (preg_split('/\s+/', $link->rel, flags: \PREG_SPLIT_NO_EMPTY) as $rel) {
                $links[] = new XRDLink($rel, $link->href, $link->type);
            }
        }
        return $links;
    }
}
