Events and event handlers
=========================

Definitions (adapted from PSR-14)
-----------

* Event - An Event is a message produced by an Emitter. Usually denoting a [state](https://en.wikipedia.org/wiki/State_(computer_science)) change. 
* Listener - A Listener is any [PHP callable](https://www.php.net/manual/en/language.types.callable.php) that expects to
  be passed an Event. Zero or more Listeners may be passed the same Event. A Listener MAY enqueue some other asynchronous
  behavior if it so chooses.
* Emitter - An Emitter is any arbitrary code that wishes to dispatch an Event. This is also known as the "calling code".
* Dispatcher - The Dispatcher is given an Event by an Emitter. The Dispatcher is responsible for ensuring that the Event
  is passed to all relevant Listeners.

Pattern
-------

We implement the [Observer pattern](https://en.wikipedia.org/wiki/Observer_pattern) using the [Mediator pattern](https://en.wikipedia.org/wiki/Mediator_pattern).

The key is that the emitter should not know what is listening to its events. The dispatcher avoids modules communicate
directly but instead through a mediator. This helps the [Single Responsibility principle](https://en.wikipedia.org/wiki/Single-responsibility_principle)
by allowing communication to be offloaded to a class that just handles communication.

How does it work? The *dispatcher*, the central object of the event dispatcher system, notifies *listeners* of an *event*
dispatched to it. Put another way: your code dispatches an event to the dispatcher, the dispatcher notifies all registered
listeners for the event, and each listener does whatever it wants with the event.

Every module can emit events, and handle them with a public method called `on` followed by the name of the event. It
must declare that it returns `EventResult`, or the application won't start:

| Value | Meaning |
| --- | --- |
| `Event::next` | Go on with the other handlers, and then with whatever the emitter does by default |
| `Event::stop` | It's done. No one else is asked |

The arguments are the ones in the emitter, in the same order. Those that the handler is expected to change are passed by
reference.

`bin/console app:events` lists the events and their handlers.

Example 1: Adding elements to the core UI
-------

> An emitter in a core twig template

```html
{% for block in handle_event('ViewAttachment', {'attachment': attachment, 'note': note, 'title': title}) %}
    {{ block | raw }}
{% endfor %}
```

> Listener

```php
/**
 * Generates the view for attachments of type Image
 *
 * @param array $vars Input from the caller/emitter
 * @param array $res I/O parameter used to accumulate or return values from the listener to the emitter
 */
public function onViewAttachment(array $vars, array &$res): EventResult
{
    if ($vars['attachment']->getMimetypeMajor() !== 'image') {
        return Event::next;
    }
    $res[] = Formatting::twigRenderFile('imageEncoder/imageEncoderView.html.twig', ['attachment' => $vars['attachment'], 'note' => $vars['note'], 'title' => $vars['title']]);
    return Event::stop;
}
```

With `handle_event`, the last argument is always the list of what to show, which starts empty.

Where the text of a note or the name of someone is shown, use `format_text` so that modules can add to it, such as custom
emojis. It emits `FormatText`, with HTML that's already safe and the note or actor that it belongs to:

```html
{{ format_text(note.getRendered(), note) }}
{{ format_text(actor.getBestName() | e, actor) }}
```

Example 2: Informing the core about an handler
-------

> Event emitted in the Attachment component

```php
Event::handle('FileResizerAvailable', [&$event_map, $mimetype]);
```

> Event listener in a plugin

```php
/**
 * @param array<string, callable[]> $event_map output, by type
 */
public function onFileResizerAvailable(array &$event_map, string $mimetype): EventResult
{
    if (GSFile::mimetypeMajor($mimetype) === 'image') {
        $event_map['image'][] = [$this, 'resizeImagePath'];
    }
    return Event::next;
}
```

Example 3: Default action
-----

An event can be emitted to perform an action, but still have a fallback as such:

```php
if (Event::handle('EventName', $args) !== Event::stop) {
    // Do default action, as no-one claimed authority on handling this event
}
```

Other documents
-----

 - [`plugins/ActivityPub/EVENTS.md`](https://github.com/YJSoft/gnu-social/blob/v3/plugins/ActivityPub/EVENTS.md)
 - [`components/FreeNetwork/EVENTS.md`](https://github.com/YJSoft/gnu-social/blob/v3/components/FreeNetwork/EVENTS.md)
 - [Queues](./queue.md), which are events handled by another process
