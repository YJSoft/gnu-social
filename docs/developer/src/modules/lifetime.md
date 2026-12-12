Initialization
--------------

Implement `onInitializePlugin`, or `onInitializeComponent` in components, to do something in each request or command, once
everything is available but before the controller is called:

```php
public function onInitializePlugin(): EventResult
{
    // Do something
    return Event::next;
}
```

This is also in requests that have nothing to do with your plugin, so it should be quick. If it's something that only has
to be done once, use `bin/install.sh` instead.

Clean Up
--------

`onCleanupPlugin`, or `onCleanupComponent`, is the same for when the controller ends, or fails. Don't count on it for anything
important, as it isn't called in commands, nor when the controller returns a `Response` by itself.
