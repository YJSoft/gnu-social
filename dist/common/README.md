GNU social
==========

After installing the package, run as root:

    gnu-social-setup --domain social.example.net --operator admin --email admin@example.net

It creates the database in the PostgreSQL of this machine, unless given another one with `--database-url`, writes the
configuration and starts the services. See `gnu-social-setup --help` for the rest of the options.

| Path | Contents |
| --- | --- |
| `/etc/gnu-social/env` | The database, the mail server and the secret that protects the sessions |
| `/etc/gnu-social/social.local.yaml` | The settings. Most can be changed in the site |
| `/etc/gnu-social/nginx.conf` | For the web server. It has to be included in its configuration |
| `/etc/gnu-social/php.d`, `/etc/gnu-social/php-fpm.conf` | The configuration of PHP, only for GNU social |
| `/var/lib/gnu-social/file` | What users upload and the keys for applications. Make backups of it and of the database |
| `/var/lib/gnu-social/var` | Cache and logs |
| `/usr/share/gnu-social` | The code. Changes are lost when upgrading |

The services are `gnu-social`, which answers the requests of the web server, `gnu-social-worker`, which handles the queue,
and `gnu-social-streaming`, which shows what's new without reloading. All of them are needed.

`gnu-social` is also the command to manage it, the same as `bin/console` in the documentation:

    gnu-social app:user --password admin
    gnu-social app:config site name "My node"

Web server
----------

Anything that isn't a file in `/usr/share/gnu-social/public` has to be handled by `/usr/share/gnu-social/public/index.php`,
with the PHP that listens in `/run/gnu-social/php.sock`. Only the group of the web server can connect to it. For Apache, with
`proxy_fcgi`, `proxy_http`, `rewrite`, `setenvif` and `ssl` enabled:

    <VirtualHost *:443>
        ServerName social.example.net
        DocumentRoot /usr/share/gnu-social/public

        SSLEngine on
        SSLCertificateFile    /etc/letsencrypt/live/social.example.net/fullchain.pem
        SSLCertificateKeyFile /etc/letsencrypt/live/social.example.net/privkey.pem

        <Directory /usr/share/gnu-social/public>
            Require all granted
            FallbackResource /index.php
        </Directory>

        ProxyPass "/api/v1/streaming" "http://127.0.0.1:4040/api/v1/streaming" upgrade=websocket flushpackets=on timeout=90 disablereuse=on
        SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
        <FilesMatch "^index\.php$">
            SetHandler "proxy:unix:/run/gnu-social/php.sock|fcgi://localhost"
        </FilesMatch>
    </VirtualHost>

Cache
-----

It's kept in files. To use Redis, which is faster, install it and the `redis` module of PHP, and set its address. Use a
database that nothing else uses, since it's emptied when upgrading:

    gnu-social app:config cache adapters '{default: "redis://127.0.0.1/1"}'

The rest is in the [System Administrator's handbook](https://yjsoft.github.io/gnu-social/administrator/).
