# GNU social

English · [한국어](README.ko.md)

[GNU social](https://www.gnu.org/software/social/) is a free social network that anyone can host. Each server, or node, has
its own people and rules, and they talk to each other and to other software, such as Mastodon, through
[ActivityPub](https://www.w3.org/TR/activitypub/). There's no central company, algorithm or ads.

It started in 2008 as Laconica, which then became StatusNet, and it's part of the [GNU project](https://www.gnu.org/) since
2013. People can write notes, reply to them, repeat and favourite them, follow others, and organise with groups, circles,
tags and collections. Almost everything is in [components](components) and [plugins](plugins), which can be changed
without touching the core.

This is a fork of **version 3**, a rewrite with Symfony that wasn't finished, to make it usable in a real server. One that
runs this code is [social.yumeka.xyz](https://social.yumeka.xyz).

## What's different in this fork

### Works with today's software

- PHP 8.2 or later, Symfony 7.4 LTS, Doctrine ORM 3 and DBAL 4. Dependencies that were abandoned were forked or replaced
- It can run in the `prod` environment, and the test suite works again and covers much more

### Federation

- Fixed following, replies, mentions, deletions, quotes and profile updates with Mastodon and others, including those with
  secure mode (authorized fetch)
- [Relays](https://joinrelay.club/), which an administrator can add in the settings
- [Custom emojis](docs/administrator/src/emojis.md), both our own and those of other servers
- Search people and notes of other servers by their address
- Failed deliveries are retried for hours, rather than lost

### Applications

- An API compatible with the one of Mastodon, for its applications: timelines, posting, polls, attachments, notifications,
  search and streaming. There are no lists nor direct messages in it
- OAuth 2 asks for consent, and people can create applications and see and revoke those with access to their account

### Interface

- New default theme, for both phones and computers, with light and dark colours
- New notes appear without reloading, and notifications are counted in the menu. Each one can choose between adding them
  right away or showing a button
- Korean translation
- The settings of the site are in a page by categories
- Public addresses have UUIDs rather than consecutive numbers

### Security and privacy

- Activities are only accepted from who has authority over them
- Requests to other servers can't reach the internal network
- Private notes are only sent to and shown to who they're for
- Password recovery, email confirmation, approval of new accounts and private sites, which weren't implemented

Many parts that were there but didn't work, such as polls, covers, circles, collections, webhooks and email notifications,
do now. All of it is in the [list of changes](https://github.com/YJSoft/gnu-social/commits/v3).

## Requirements

| Component | Requirement |
| --- | --- |
| PHP | 8.2 or later, with FPM and `ctype`, `curl`, `dom`, `ffi`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `pdo_pgsql`, `simplexml`, `sodium` and `xml` |
| Images | libvips 8.7 or later. It's used through FFI, so there's no need for the `vips` module of PHP |
| Database | PostgreSQL 10 or later. MariaDB and MySQL aren't supported |
| Cache | Files, or Redis, which is faster, with the `redis` module of PHP |
| Web server | Apache 2.4.47 or later, nginx or similar, with HTTPS |
| Optional | `opcache` (much faster), `pcntl` (streaming), `ffmpeg` (video and audio), a mail server |

The PHP libraries are installed by [Composer](https://getcomposer.org); see [`composer.json`](composer.json) and the ones
of each plugin. These are used from our own forks:
[activitypub](https://github.com/YJSoft/activitypub), [XRD](https://github.com/YJSoft/XRD) and
[php-doc-check](https://github.com/YJSoft/php-doc-check).

## Installation

The easiest ways are the [repository for Debian and the package for Arch Linux](docs/administrator/src/install/packages.md)
and the [Docker image](docs/administrator/src/install/docker_image.md). Without them, in short, once there's a database and [`.env.local` and `social.local.yaml`](docs/administrator/src/install/bin-configure.md)
are written:

```sh
git clone -b v3 https://github.com/YJSoft/gnu-social.git /var/www/social && cd /var/www/social
composer install --no-dev
php bin/console app:install --operator=administrator --email=admin@example.net
```

The domain can't be changed later, since other servers identify people by it. These explain each step, and are also in
[yjsoft.github.io/gnu-social](https://yjsoft.github.io/gnu-social/):

| Document | Contents |
| --- | --- |
| [Installation without Docker](docs/administrator/src/install/no_docker_shell.md) | Packages, PHP-FPM, database and configuration |
| [Installation with packages](docs/administrator/src/install/packages.md) | In Debian, with its repository for apt, and in Arch Linux |
| [Installation with the Docker image](docs/administrator/src/install/docker_image.md) | With `docker compose` and two files |
| [Installation with Docker from the code](docs/administrator/src/install/docker_shell.md) | With `bin/configure`, to change the code or use only some containers |
| [Web server](docs/administrator/src/install/no_docker_shell.md#web-server) | Examples for Apache and nginx |
| [Queue](docs/administrator/src/queue.md) | **Required**: without it nothing is federated nor notified |
| [Streaming](docs/administrator/src/streaming.md) | Optional, to show what's new without reloading |
| [Upgrading](docs/administrator/src/upgrading.md) and [backups](docs/administrator/src/backups.md) | |

### Web server

Three things are needed, and the documents above have the complete examples:

1. Serve only the `public` folder. The one above it has passwords and private files
2. Handle the requests for files that don't exist with `public/index.php`
3. If using streaming, forward `/api/v1/streaming` to `127.0.0.1:4040`, with support for WebSocket

## Development

[`docs/developer`](docs/developer/src/SUMMARY.md) explains the architecture, the events and how to write plugins. The tests
are run with `bin/phpunit`. Problems and suggestions are welcome in the [issues](https://github.com/YJSoft/gnu-social/issues).

## License

[GNU Affero General Public License](https://www.gnu.org/licenses/agpl-3.0.html), version 3 or later. If you change it and
let others use it through the network, you have to offer them your source code. [CREDITS.md](CREDITS.md) has those who made
GNU social.
