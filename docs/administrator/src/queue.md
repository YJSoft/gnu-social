## Queues and daemons

Some activities that GNU social needs to do, like delivering notes to other
servers with ActivityPub or sending notifications, are queued and done in the
background by a worker, so that users don't have to wait for them.

**Without a worker running, nothing is federated nor notified.**

The worker is the following command. `high` and `low` are the two queues, the
first one has priority:

```sh
php bin/console messenger:consume high low --limit=200 --memory-limit=256M --time-limit=3600
```

It exits after reaching any of the limits, or after losing the connection to
the database, so something has to start it again. The docker configuration has a
`worker` service that does so, and the packages `gnu-social-worker`.

### Running with systemd

Create `/etc/systemd/system/social-worker.service`, with the user that owns
the GNU social files:

```ini
[Unit]
Description=GNU social queue worker
After=network-online.target postgresql.service redis-server.service

[Service]
User=social
WorkingDirectory=/var/www/social
ExecStart=/usr/bin/php bin/console messenger:consume high low --limit=200 --memory-limit=256M --time-limit=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

and enable it with `systemctl enable --now social-worker`.

The worker keeps running the old code after an upgrade or a change in the
configuration, so restart it afterwards.

### Storage

Where the messages are stored is defined by `MESSENGER_TRANSPORT_DSN_HIGH` and
`MESSENGER_TRANSPORT_DSN_LOW` in `.env.local`. See the [Symfony
documentation](https://symfony.com/doc/current/messenger.html#transport-configuration)
for the possible values.

### Failures

Messages that keep failing are moved to the `failed` queue:

```sh
php bin/console messenger:failed:show    # List them
php bin/console messenger:failed:retry   # Try again
php bin/console messenger:failed:remove  # Forget about them
```
