Cache
=====

In the Database chapter you've learned how
GNU social allows you to store data in the
database. Depending on your server's
specification, the database can be a bottleneck. 
To mitigate that, you can make use of an in-memory
data structure storage to [cache](https://en.wikipedia.org/wiki/Cache_(computing))
previous database requests. Using it is a great way of
making GNU social run quicker. GNU social supports many
adapters to different storages.

What's used is chosen by whoever runs the node, see [Configuration](../administrator/configuration.html#cache). Redis is the
one that has more functionality, but everything has to work with any of them, so always use `App\Core\Cache` instead of
accessing it directly.

Store
-----

`Cache::get` returns what's in the cache or, if it isn't there, calls the function and stores its result:

```php
$favourites = Cache::get(
    "note-favourites-{$note->getId()}",
    fn () => DB::findBy(NoteFavourite::class, ['note_id' => $note->getId()]),
);
```

Keys are shared by everything, so start them with something that only your module has. If the result depends on anything,
such as who is looking, that has to be part of the key too.

`Cache::set($key, $value, ttl: 3600)` stores something directly. `ttl` is in seconds, and without it there's no limit.

Delete
------

Whatever is stored has to be deleted when it changes, and after `DB::flush()`, or someone could store the old value again:

```php
DB::flush();
Cache::delete("note-favourites-{$note->getId()}");
```

Notes and people can be deleted as well, so handle `NoteDeleteRelated` if you're storing something about them.

Lists, maps and counters
------------------------

With Redis these don't need to read and write the whole value. With the others they work, but more slowly.

| Function | Use |
| --- | --- |
| `getList`, `setList`, `deleteList` | Lists. `getList` can return just a part, and `max_count` limits how many are kept |
| `listPushLeft`, `listPushRight` | Add something to either end of a list, if it's there |
| `getListPartialCache` | A list of which only the beginning is stored, such as a feed |
| `getHashMap`, `setHashMap`, `getHashMapKey` | Values by key |
| `incr` | Add one to a counter, for instance to limit attempts |
