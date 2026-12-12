# No Docker and shell installation

The examples are for Debian and its derivatives, with the node in `/var/www/social`, running as its own `social` user.

## Prerequisites

 - PHP 8.2 or later, with PHP-FPM. It's tested with 8.4
 - PostgreSQL 10 or later, which is what's tested. MariaDB 10.5 or later may also work
 - Redis, recommended. Without it, use another [cache](#configuration)
 - [Composer](https://getcomposer.org) 2 and `git`
 - A web server, such as Apache or nginx
 - Something that keeps the [queue](#queues-and-daemons) running, such as systemd
 - Optionally, a mail server, to recover passwords and to notify, and `ffmpeg`, for video and audio

### PHP modules

| Module | Used for |
| --- | --- |
| `ctype`, `curl`, `dom`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `simplexml`, `sodium`, `xml` | Required |
| `pdo_pgsql` or `pdo_mysql` | The database |
| `vips` | Images, by the ImageEncoder plugin |
| `pcntl` | [Streaming](../streaming.md), only in the command line |
| `redis` | The cache, if using Redis |
| `opcache` | Performance, it makes a big difference |

In Debian 13, which has PHP 8.4:

```sh
apt install git unzip composer postgresql redis-server ffmpeg \
    php8.4-{fpm,cli,curl,intl,mbstring,opcache,pgsql,redis,xml}
```

The `vips` module isn't in Debian. Get it from [PECL](https://pecl.php.net/package/vips) (`apt install php-pear php8.4-dev
libvips-dev`, then `pecl install vips` and enable it), or from the [repository of Ondřej Surý](https://packages.sury.org/php/)
as `php8.4-vips`.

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
run them as the owner of the files, with its own PHP-FPM pool, in `/etc/php/8.4/fpm/pool.d/social.conf`:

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
