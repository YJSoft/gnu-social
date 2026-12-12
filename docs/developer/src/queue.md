# Queue

What takes long, or depends on others, such as sending notes to other servers with ActivityPub, emails and XMPP messages,
is queued and done by another process, so that users don't have to wait.

## Running Queues

```sh
php bin/console messenger:consume high low -vv
```

See [how to keep it running](../administrator/queue.html) in a node. It loads the code when it starts, so stop it and start
it again after changing something. GNU social uses Symfony, therefore the [documentation on
queues](https://symfony.com/doc/current/messenger.html) might be useful.

## Definitions

* Message - A Message holds the data to be handled (a variable) and the queue name (a string). 
* QueueHandler - A QueueHandler is an event listener that expects to receive data from the queue.
* Enqueuer - An Enqueuer is any arbitrary code that wishes to send data to a queue.
* Transporter - The Transporter is given a Message by an Enqueuer. The Transporter is responsible
  for ensuring that the Message is passed to all relevant QueueHandlers.

## Using Queues

Queues are akin to events.

In your plugin you can call `App\Core\Queue::enqueue` and send a message to
be handled by the queue:

```php
Queue::enqueue(payload: [$actor, $note], queue: 'MyFirstQueue', priority: false);
```

and then receive it, in the worker, with a method called `onQueue` followed by the name of the queue. The
elements of the payload are its arguments, followed by `$retry_args`:

```php
public function onQueueMyFirstQueue(Actor $actor, Note $note, array &$retry_args): EventResult
{
    // Do something
    return Event::stop;
}
```

Return `Event::stop` once it's done. With `Event::next`, meaning that no one handled it, or
an exception, it's tried again later. `$retry_args` is kept between attempts.

GNU social comes with the following queues:

| Queue | Payload | Purpose |
| --- | --- | --- |
| `NotificationLocal` | `Actor $sender, Activity $activity, Actor $target, ?string $reason` | Notify a local actor, by each of the means they've chosen |
| `NotificationRemote` | `Actor $sender, Activity $activity, Actor[] $targets, ?string $reason` | Tell the protocols in use, like ActivityPub, to distribute the activity |
| `ActivitypubPostman` | `Actor $sender, Activity $activity, string $inbox, Actor[] $to_actors` | Deliver an activity to an inbox |
| `ActivitypubInbox` | `ActivitypubActor $ap_actor, Actor $actor, AbstractObject $type` | Process an activity that was received |
| `ActivitypubAccept` | `Actor $sender, string $accept, string $inbox` | Accept a subscription |
| `ActivitypubQuote` | `int $note_id, int $depth` | Fetch the note that another one quotes |
| `ActivitypubRefreshActor` | `int $actor_id` | Update what we know about someone |
| `ActivitypubRelay` | `Actor $sender, Activity $activity, string $inbox` | Deliver an activity to a relay |
| `Webhook` | `string $type, string $hook_target, Actor $actor, array $args` | Call the webhook of an actor |
