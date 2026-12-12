<?php

declare(strict_types = 1);

namespace Component\FreeNetwork\Util\WebfingerResource;

use App\Core\Event;
use App\Core\Log;
use App\Core\Router;

use App\Entity\Actor;
use App\Util\Common;
use Component\FreeNetwork\Entity\FreeNetworkActorProtocol;
use Component\FreeNetwork\Exception\WebfingerReconstructionException;
use Component\FreeNetwork\Util\WebfingerResource;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use XRD\Document as XRDDocument;
use XRD\Element\Link as XRDLink;

/**
 * WebFinger resource for Profile objects
 *
 * @package   GNUsocial
 *
 * @author    Mikael Nordfeldth
 * @author    Diogo Peralta Cordeiro
 * @copyright 2013, 2021 Free Software Foundation, Inc.
 * @license   http://www.fsf.org/licensing/licenses/agpl-3.0.html AGPL 3.0
 */
#[Exclude] // It isn't a service
class WebfingerResourceActor extends WebfingerResource
{
    public const PROFILEPAGE = 'http://webfinger.net/rel/profile-page';

    public function __construct(Actor $object)
    {
        // The type argument above verifies that it's our class
        parent::__construct($object);
    }

    public function getAliases(): array
    {
        $aliases = [];

        try {
            // Try to create an acct: URI if we're dealing with a profile
            $aliases[] = $this->reconstructAcct();
        } catch (WebfingerReconstructionException $e) {
            Log::debug("WebFinger reconstruction for Profile failed (id={$this->object->getId()})");
        }

        return array_merge($aliases, parent::getAliases());
    }

    /**
     * Reconstruct WebFinger acct: from object
     *
     * @throws WebfingerReconstructionException
     *
     * @return null|array|false|mixed|string|string[]
     */
    public function reconstructAcct()
    {
        $acct = null;

        if (Event::handle('StartWebFingerReconstruction', [$this->object, &$acct]) !== Event::stop) {
            // The address of remote actors may have a different host than their URI
            $addr = $this->object->getIsLocal() ? null : FreeNetworkActorProtocol::getByPK(['actor_id' => $this->object->getId()])?->getAddr();
            if (!\is_null($addr)) {
                return $addr;
            }
            $host = $this->object->getIsLocal() ? Common::config('site', 'server') : parse_url($this->object->getUri(Router::ABSOLUTE_URL), \PHP_URL_HOST);
            if (empty($this->object->getNickname()) || empty($host)) {
                throw new WebfingerReconstructionException();
            }
            $acct = mb_strtolower(\sprintf('acct:%s@%s', $this->object->getNickname(), $host));

            Event::handle('EndWebFingerReconstruction', [$this->object, &$acct]);
        }

        return $acct;
    }

    public function updateXRD(XRDDocument $xrd)
    {
        if (Event::handle('StartWebFingerProfileLinks', [$xrd, $this->object]) !== Event::stop) {

            // Profile page, can give more metadata from Link header or HTML parsing
            $xrd->links[] = new XRDLink(
                self::PROFILEPAGE,
                $this->object->getUrl(Router::ABSOLUTE_URL),
                'text/html',
            );

            //            // XFN
            //            $xrd->links[] = new XRDLink('http://gmpg.org/xfn/11',
            //                $this->object->getUrl(), 'text/html');
            //            if ($this->object->isPerson()) {
            //                // FOAF for user
            //                $xrd->links[] = new XRDLink('describedby',
            //                    common_local_url('foaf',
            //                        ['nickname' => $this->object->getNickname()]),
            //                    'application/rdf+xml');
            //
            //                // nickname discovery for apps etc.
            //                $link = new XRDLink('http://apinamespace.org/atom',
            //                    common_local_url('ApiAtomService',
            //                        ['id' => $this->object->getNickname()]),
            //                    'application/atomsvc+xml');
            //                // XRDDocument must implement changing properties first           $link['http://apinamespace.org/atom/username'] = $this->object->getNickname();
            //                $xrd->links[] = clone $link;
            //
            //                $link = new XRDLink('http://apinamespace.org/twitter', $apiRoot);
            //                // XRDDocument must implement changing properties first            $link['http://apinamespace.org/twitter/username'] = $this->object->getNickname();
            //                $xrd->links[] = clone $link;
            //            } elseif ($this->object->isGroup()) {
            //                // FOAF for group
            //                $xrd->links[] = new XRDLink('describedby',
            //                    common_local_url('foafgroup',
            //                        ['nickname' => $this->object->getNickname()]),
            //                    'application/rdf+xml');
            //            }

            Event::handle('EndWebFingerProfileLinks', [$xrd, $this->object]);
        }
    }
}
