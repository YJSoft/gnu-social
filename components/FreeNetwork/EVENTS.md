# Events of the FreeNetwork component

Handlers return `Event::next` or `Event::stop`. When there's a `Start` and an `End`, stopping the first one also skips what's
done by default and the second one.

## Protocols

**AddFreeNetworkProtocol**: Add a protocol, see [README.md](README.md)
* `array &$protocols`  Names of the classes

**FreeNetworkFindMentions**: Find who is mentioned in a note
* `string $target`  Address, as `nickname@example.org`
* `?Actor &$actor`  Who it is, if known

**FreeNetworkFoundXrd**: Find who is described by the WebFinger document of a URL that was mentioned in a note
* `XML_XRD $xrd`
* `?Actor &$actor`  Who it is, if known

**FreeNetworkActorCanAdmin**: Whether someone from another site can manage someone else. Emitted by `Actor::canModerate` and alike
* `Actor $actor`
* `Actor $other`
* `bool &$canAdmin`

## Host metadata

**StartHostMetaLinks**, **EndHostMetaLinks**: Change the links in `/.well-known/host-meta`
* `XML_XRD_Element_Link[] &$links`

## WebFinger

**StartGetWebFingerResource**, **EndGetWebFingerResource**: Find what a request to `/.well-known/webfinger` is about
* `string $resource`             The URI that was requested
* `?WebfingerResource &$target`  What it is
* `array $args`                  Other parameters of the request, such as `rel`

**StartWebFingerReconstruction**, **EndWebFingerReconstruction**: Get the `acct:` address of someone
* `Actor $actor`
* `?string &$acct`

**StartWebFingerProfileLinks**, **EndWebFingerProfileLinks**: Change the description of someone
* `XML_XRD $xrd`
* `Actor $actor`

**StartWebFingerNoticeLinks**, **EndWebFingerNoticeLinks**: Change the description of a note
* `XML_XRD $xrd`
* `Note $note`

## Looking up others

**StartDiscoveryMethodRegistration**, **EndDiscoveryMethodRegistration**: Add ways of finding the description of a URI
* `Discovery $disco`  Call its `registerMethod` with the name of a class that extends `LrddMethod`

**UrlBlacklistTest**: Emitted before fetching an address. Throw an exception to prevent it
* `string $url`
