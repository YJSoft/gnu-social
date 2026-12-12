# Docker image

[`ghcr.io/yjsoft/gnu-social`](https://github.com/YJSoft/gnu-social/pkgs/container/gnu-social) has everything that GNU social
needs, for `amd64` and `arm64`. There's no need to download the code. It's updated with each change that passes the tests.

You'll need a domain, the ports 80 and 443, and [Docker](https://docs.docker.com/engine/install/) with its `compose` plugin.

{{#include dns.md}}

## Installation

In a new folder, download [`compose.yaml`](https://github.com/YJSoft/gnu-social/blob/v3/docker/image/compose.yaml):

```sh
mkdir gnu-social && cd gnu-social
curl -fsSLO https://raw.githubusercontent.com/YJSoft/gnu-social/v3/docker/image/compose.yaml
```

Create `.env` next to it, with your domain. **It can't be changed later**, since other servers identify users by it:

```sh
cat > .env <<EOF
DOMAIN=social.example.net
NAME="My node"
POSTGRES_PASSWORD=$(openssl rand -hex 32)
EOF
chmod 600 .env
```

| Variable | Description |
| --- | --- |
| `DOMAIN` | The address of the node |
| `NAME` | Its name. Only used the first time; after that, change it in the site |
| `POSTGRES_PASSWORD` | Only used by the containers. Letters and numbers, as it goes in an URL. Don't change it after the first time |
| `MAILER_DSN` | The mail server, such as `smtp://user:password@mail.example.net:587`. Without it no emails are sent |
| `SOCIAL_VERSION` | A [version](https://github.com/YJSoft/gnu-social/pkgs/container/gnu-social/versions) of the image, such as `sha-0123abc`, instead of the last one |

Start it, which also creates the database and gets a certificate from Let's Encrypt, and then create the administrator. It
asks for their password:

```sh
docker compose up -d --wait
docker compose exec php social console app:install --operator=administrator --email=admin@example.net
```

That's all: open `https://` followed by your domain. To try it in your machine use `localhost` as the domain, and accept the
certificate that the browser doesn't know.

If something fails, see `docker compose ps` and `docker compose logs`.

## Services

| Service | What it does |
| --- | --- |
| `caddy` | Gets and renews the certificate, and sends the requests to `web` |
| `web` | The web server |
| `php` | Answers the requests. When it starts, it installs or upgrades GNU social |
| `worker` | The [queue](../queue.md) |
| `streaming` | Shows what's new [without reloading](../streaming.md) |
| `db` | PostgreSQL |
| `redis` | The cache |

What has to be kept is in volumes: `database`, `data` with the rest, and `caddy` with the certificate. In `data`,
`social.local.yaml` has the [settings](../configuration.md), `env` is what the rest of the documentation calls `.env.local`,
`file` has what users upload and `var` the cache and the logs.

`social console` is what the rest of the documentation calls `bin/console`:

```sh
docker compose exec php social console app:user --password administrator
docker compose exec php social console app:config site name "Another name"
```

## With another web server

If something else already uses the ports 80 and 443, such as nginx in the same machine, don't start `caddy`. If it's
already running, run `docker compose down` first. Then create `compose.override.yaml`:

```yaml
services:
    caddy:
        profiles: [disabled]
    web:
        ports:
            - "127.0.0.1:8080:80"
```

And send the requests to it, with the original address and protocol. In nginx:

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 90s;
    client_max_body_size 20M;
}
```

Keep the `127.0.0.1`, since `web` trusts what it's told about where the requests come from.

## Backups

```sh
docker compose exec -T db pg_dump -U postgres --format=custom social > social.dump
docker compose exec -T php tar -C /data -cz --exclude=./var . > data.tar.gz
```

Keep `.env` too. See [Backups](../backups.md) for why each of them is needed.

## Upgrading

Make a backup, and then:

```sh
docker compose pull
docker compose up -d --wait
```

The database is upgraded when `php` starts. Check from time to time if
[`compose.yaml`](https://github.com/YJSoft/gnu-social/commits/v3/docker/image/compose.yaml) has changed.

If you installed it [from the code](./docker_shell.md), this image can't use its folders directly. There's no need to change:
that method is still supported.
