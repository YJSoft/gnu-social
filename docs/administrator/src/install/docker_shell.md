# Docker Installation

This is for changing the code, or for having only some of the services in containers. Otherwise, it's easier to use the
[image with everything](./docker_image.md).

## Installation with Docker

This installation method requires
[Docker](https://docs.docker.com/engine/install/) and [Docker
Compose](https://docs.docker.com/compose/install/). Use
`bin/configure` and pick `docker`, which enables all needed services
as containers, or `mixed` which lets you pick which services you'd
like to create containers for. This way you can use services in the
host machine, which may be useful if your host already has a
webserver, for instance.

If you elect to not use some service containers, check [Install without
Docker with shell access](./no_docker_shell.md) for details on
the configuration of each service.

Please remember that for the installation `configure` script to use docker,
it is necessary that the executing user is in the docker group.

## Prerequisites

In order to host your GNU social instance, you'll need:
 - A domain
 - `docker`, with its `compose` plugin. The old `docker-compose` also works if it's recent enough to understand the files

If you don't have a fixed public IP or if you're behind a NAT, use a dynamic DNS service,
so that your domain follows your IP address.

If you want to install locally for development or experimenting purposes,
you can use `localhost` as the `root domain` while configuring the installation.
If you then specify a subdomain, don't forget to add it in the `/etc/hosts` file.

{{#include dns.md}}

{{#include tls.md}}

{{#include no_tls.md}}

## Configuration

{{#include bin-configure.md}}

## Permissions

There's nothing to do. The folder remains owned by you, and the container, which uses the user and group 82 (`www-data`),
gets permission to change only `var`, `file`, `.env.local` and `social.local.yaml`.

## Running

Start everything from the root of the project (the folder where the `.git` folder is) with:

```sh
docker compose up -d
```

The first time it builds the image, with PHP from [Alpine Linux](https://alpinelinux.org) and nothing to compile, downloads
the dependencies and creates the tables. The site answers with an error until that ends. See how it's going with
`docker compose logs -f php`, and stop it with `docker compose down`.

| Service | What it does |
| --- | --- |
| `nginx` | The web server, the only one that can be reached from outside |
| `certbot` | Renews the certificate |
| `php` | Answers the requests. When it starts, it installs or upgrades GNU social |
| `worker` | The [queue](../queue.md) |
| `streaming` | Shows what's new [without reloading](../streaming.md) |
| `db` | PostgreSQL |
| `redis` | The cache |

`docker-compose.yaml` is replaced by `bin/configure`, so put your changes in `docker-compose.override.yaml`.

To use the [commands](../configuration.md), run them in the `php` service as its user:

```sh
docker compose exec php social console app:user --password administrator
```

## Upgrading

Make a [backup](../backups.md), and then:

```sh
git pull
docker compose build --pull
docker compose up -d --force-recreate
```

If you installed it with a version that used the `gsocial/php` image, run `bin/configure` again before that.
