# FreeNetwork component for GNU social

What's common to all the protocols that connect this site with others:

 - Answers to WebFinger ([RFC 7033](https://www.rfc-editor.org/rfc/rfc7033)) and Web Host Metadata
   ([RFC 6415](https://www.rfc-editor.org/rfc/rfc6415)) requests, so that others can find the people who are here
 - Finds people and notes of other sites, with Link-based Resource Descriptor Discovery (LRDD) and the protocols
 - Gives each activity to the protocols, so that they deliver it
 - Has the feeds with what comes from other sites

A protocol is a plugin, such as ActivityPub, that adds its class in the `AddFreeNetworkProtocol` event. It must have these
functions:

```php
// Find someone or something by its address
public static function freeNetworkGrabRemote(string $uri, ?Actor $on_behalf_of = null): null|Actor|Note;

// Deliver an activity. It's called by the queue
public static function freeNetworkDistribute(Actor $sender, Activity $activity, array $targets, ?string $reason = null): void;
```

See [EVENTS.md](EVENTS.md) for the other events.
