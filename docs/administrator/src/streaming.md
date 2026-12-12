# Streaming

What's new can be shown without having to reload, both in the site and in the applications that use the API of Mastodon.
It's optional: without it, everything works the same but has to be reloaded.

In the site, new notes are added to the feed right away, without moving what's being read. In *Settings › Timeline* each one
can choose to have a button that says how many there are instead.

It's already running if you installed it with docker or with the packages.

Since PHP would need a worker for each page that's open, a command keeps all of the connections:

```sh
bin/console streaming:serve
```

It has to be always running, and started again when it ends, which it does if something fails or it uses too much memory.
For instance, with systemd, in `/etc/systemd/system/social-streaming.service`:

```ini
[Unit]
Description=GNU social streaming
After=postgresql.service redis-server.service network.target

[Service]
User=social
Group=social
WorkingDirectory=/var/www/social
ExecStart=/usr/bin/php -d memory_limit=512M bin/console --env=prod streaming:serve
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

It has to run as the same user as the site and the queue, and be restarted after upgrading.

## Web server

`/api/v1/streaming` has to be forwarded to it, and nothing else. It trusts the last address in `X-Forwarded-For`, so it
shouldn't be reachable from anywhere else.

In Apache (2.4.47 or later), with `proxy_http` enabled. With the `prefork` MPM each connection takes one process, so `event`
should be used:

```apache
ProxyPass "/api/v1/streaming" "http://127.0.0.1:4040/api/v1/streaming" upgrade=websocket flushpackets=on timeout=90 disablereuse=on
```

In nginx:

```nginx
location /api/v1/streaming {
    proxy_pass http://127.0.0.1:4040;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_buffering off;
    proxy_read_timeout 90s;
}
```

`https://your.site/api/v1/streaming/health` answers `OK` when it works.

## Configuration

In `social.local.yaml`, with these defaults:

```yaml
parameters:
  locals:
    streaming:
      enabled: true
      address: 127.0.0.1:4040
      socket: '%kernel.project_dir%/var/streaming.sock'
      max_connections: 400
      max_connections_per_address: 30
```
