# Packages for Debian and Arch Linux

They have everything that GNU social needs: its own PHP-FPM, the [queue](../queue.md) and [streaming](../streaming.md) as
systemd services, and a command to configure it. Each change is tested by installing, using and upgrading them in Debian 12,
Debian 13 and Arch Linux.

## Getting them

They're in the artifacts of the [last run](https://github.com/YJSoft/gnu-social/actions/workflows/packages.yml?query=branch%3Av3)
of the tests, for which you have to be logged in to GitHub. Or make them yourself.

In Debian:

```sh
apt install build-essential composer debhelper git unzip
git clone -b v3 https://github.com/YJSoft/gnu-social.git && cd gnu-social
dist/debian/build.sh
apt install ./gnu-social_*.deb
```

In Arch Linux:

```sh
git clone -b v3 https://github.com/YJSoft/gnu-social.git && cd gnu-social/dist/arch
makepkg --syncdeps --install
pacman -S --needed postgresql nginx
```

{{#include dns.md}}

## Configuration

As root:

```sh
gnu-social-setup --domain social.example.net --name "My node" --operator administrator --email admin@example.net
```

It asks for the password of the administrator, creates a database in the PostgreSQL of this machine and starts the services.
`gnu-social-setup --help` shows the options to use another database or mail server. **The domain can't be changed later**,
since other servers identify users by it.

What's left is the web server. Get a certificate, for instance with [certbot](https://certbot.eff.org/), check its path in
`/etc/gnu-social/nginx.conf`, and then include that file in the configuration of nginx:

```sh
ln -s /etc/gnu-social/nginx.conf /etc/nginx/sites-enabled/gnu-social # In Debian
```

In Arch Linux, add `include /etc/gnu-social/nginx.conf;` inside of `http { }` in `/etc/nginx/nginx.conf`. There's an example
for Apache in `/usr/share/doc/gnu-social/README.md`.

## Where things are

| | |
| --- | --- |
| `/etc/gnu-social/env` | What the rest of the documentation calls `.env.local` |
| `/etc/gnu-social/social.local.yaml` | [Settings](../configuration.md). Most can be changed in the site |
| `/etc/gnu-social/php.d`, `/etc/gnu-social/php-fpm.conf` | PHP, only for GNU social. Here's where `ffi`, needed for images, is enabled |
| `/var/lib/gnu-social/file` | What users upload and the keys for applications |
| `/var/lib/gnu-social/var` | Cache and [logs](../configuration.md) |
| `gnu-social` | The command that the rest of the documentation calls `bin/console` |
| `gnu-social.service`, `gnu-social-worker.service`, `gnu-social-streaming.service` | The site, the queue and streaming |

After changing `env` or `php.d` by hand, run `gnu-social-setup --upgrade`.

## Upgrading

Make a [backup](../backups.md) and install the new package in the same way. The database is upgraded and the services
restarted automatically. If the database wasn't available at that time, run `gnu-social-setup --upgrade` later.
