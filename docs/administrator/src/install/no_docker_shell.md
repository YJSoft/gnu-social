# No Docker and shell installation

In Debian and Arch Linux, the [packages](./packages.md) do all of this.

The examples are for Debian and its derivatives, with the node in `/var/www/social`, running as its own `social` user.

## Prerequisites

 - PHP 8.2 or later, with PHP-FPM. Each change is tested with 8.2, 8.4 and 8.5
 - PostgreSQL 10 or later. MariaDB and MySQL aren't supported
 - libvips 8.7 or later, for images
 - Optionally Redis, which is faster than keeping the [cache](#configuration) in files
 - [Composer](https://getcomposer.org) 2 and `git`
 - A web server, such as Apache or nginx
 - Something that keeps the [queue](#queues-and-daemons) running, such as systemd
 - Optionally, a mail server, to recover passwords and to notify, and `ffmpeg`, for video and audio

### PHP modules

| Module | Used for |
| --- | --- |
| `ctype`, `curl`, `dom`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `simplexml`, `sodium`, `xml` | Required |
| `pdo_pgsql` | The database |
| `ffi` | Images. The ImageEncoder plugin uses libvips through it |
| `pcntl` | [Streaming](../streaming.md), only in the command line |
| `redis` | The cache, if using Redis |
| `opcache` | Performance, it makes a big difference |

In Debian 12 and 13:

```sh
apt install git unzip composer postgresql redis-server ffmpeg libvips42 \
    php-{fpm,cli,curl,intl,mbstring,pgsql,redis,xml}
```

In Debian 13 libvips is `libvips42t64`, which the command above also installs. `ffi` and `sodium` come with PHP.

The `vips` module of PHP, which previous versions needed, isn't used anymore and can be uninstalled. Instead, `ffi` has
to be enabled. By default it only is in the command line, so set `ffi.enable` to `true` for PHP-FPM, as in the
[pool below](#getting-the-code). If it isn't, uploading images fails with `Unable to open library 'libvips.so.42'`.

The limits of PHP also apply to what's uploaded, so set `upload_max_filesize` and `post_max_size` to something higher than
the size of the files you want to allow.

{{#include dns.md}}

{{#include tls.md}}

{{#include no_tls.md}}

## Getting the code

```sh
adduser --system --group --home /var/www/social social
sudo -u social git clone -b v3 https://github.com/YJSoft/gnu-social.git /var/www/social
cd /var/www/social
```

`public` is the only folder that the web server has to read. PHP and the queue write in `var` and `file`, so it's easier to
run them as the owner of the files, with its own PHP-FPM pool, in `/etc/php/8.4/fpm/pool.d/social.conf` (with your version of PHP):

```ini
[social]
user = social
group = social
listen = /run/php/social.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 16M
php_admin_value[post_max_size] = 20M
php_admin_value[ffi.enable] = true
```

## Creating the database

```sh
sudo -u postgres createuser --pwprompt social
sudo -u postgres createdb --owner=social --encoding=UTF8 --template=template0 social
```

## Configuration

{{#include bin-configure.md}}

## Web server

All the requests for files that don't exist should be handled by `public/index.php`. Only the
`public` folder should be served, never the one above it, as it has passwords and private files.

For Apache, with PHP-FPM and the `rewrite`, `proxy_fcgi` and `setenvif` modules enabled:

```apache
<VirtualHost *:443>
    ServerName social.example.net
    DocumentRoot /var/www/social/public

    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/social.example.net/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/social.example.net/privkey.pem

    <Directory /var/www/social/public>
        Require all granted
        AllowOverride None
        FallbackResource /index.php
    </Directory>

    SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
    <FilesMatch "^index\.php$">
        SetHandler "proxy:unix:/run/php/social.sock|fcgi://localhost"
    </FilesMatch>
</VirtualHost>
```

For nginx:

```nginx
server {
    listen 443 ssl http2;
    server_name social.example.net;
    root /var/www/social/public;

    ssl_certificate     /etc/letsencrypt/live/social.example.net/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/social.example.net/privkey.pem;

    client_max_body_size 15M;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/social.sock;
    }

    location ~ \.php$ {
        return 404;
    }
}
```

To show what's
new without reloading, also forward `/api/v1/streaming` to its service, see [Streaming](../streaming.md#web-server).

If there's a proxy in front of the web server, make sure that it keeps the `Host` header and
that the web server knows the real address of the visitors and that they're using HTTPS.

{{#include ../queue.md}}
