<?php

declare(strict_types = 1);

namespace Component\FreeNetwork\Util\WebfingerResource;

use App\Core\Event;
use App\Entity\Note;
use Component\FreeNetwork\Util\WebfingerResource;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use XRD\Document as XRDDocument;
use XRD\Element\Link as XRDLink;

/**
 * WebFinger resource for Note objects
 *
 * @package   GNUsocial
 *
 * @author    Mikael Nordfeldth
 * @copyright 2013 Free Software Foundation, Inc.
 * @license   http://www.fsf.org/licensing/licenses/agpl-3.0.html AGPL 3.0
 *
 * @see      http://status.net/
 */
#[Exclude] // It isn't a service
class WebfingerResourceNote extends WebfingerResource
{
    public function __construct(?Note $object = null)
    {
        // The type argument above verifies that it's our class
        parent::__construct($object);
    }

    public function getAliases(): array
    {
        return [$this->object->getUrl()];
    }

    /**
     * Update given XRD with self's data
     */
    public function updateXRD(XRDDocument $xrd)
    {
        if (Event::handle('StartWebFingerNoticeLinks', [$xrd, $this->object]) !== Event::stop) {
            $xrd->links[] = new XRDLink('alternate', $this->object->getUrl(), 'text/html');
            $xrd->links[] = new XRDLink('self', $this->object->getUrl(), 'application/activity+json');
            Event::handle('EndWebFingerNoticeLinks', [$xrd, $this->object]);
        }
    }
}
