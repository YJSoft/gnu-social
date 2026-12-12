`bin/configure` asks for the settings of the node and writes them in
`.env.local` and, if using any docker service, in `docker-compose.yaml` and the
`docker` folder. It can be run again to change them. It asks for:

 - Which services should be handled by docker: all (`docker`), some (`mixed`) or none (`external`)
 - The kind of database, its name, user and password. If it isn't handled by
   docker, also the address in the form `postgresql://user:password@host:5432/name`
 - Whether to build the PHP container locally, which is slower but may perform better
 - The domain, and optionally a subdomain. **It can't be changed later**, since other
   servers identify users by it
 - Whether to get a certificate from Let's Encrypt, and the email address to register it with.
   Otherwise, a self signed certificate is created
 - The name of the node and the ports to use
 - Who can see the node and register (the site profile)
 - Optionally, the nickname and password of the administrator, which is created
   during the installation

The size of the keys and the validity of self signed certificates can be changed with the
`RSA_KEY_SIZE` and `SELF_SIGNED_CERTIFICATE_TTL` environment variables.

It requires `whiptail` or `dialog`. Without them, or if you aren't using docker, you can
write `.env.local` by hand:

```sh
APP_ENV=prod
APP_SECRET=             # openssl rand -hex 32
CONFIG_DOMAIN=social.example.net
CONFIG_NODE_NAME="My node"
DATABASE_URL="postgresql://social:password@127.0.0.1:5432/social?serverVersion=17&charset=utf8"
MAILER_DSN=sendmail://default
```

The remaining settings are in `social.yaml`. Don't edit it, put the ones you want to
change in `social.local.yaml` instead or use the administration panel.

If not using docker, the address of Redis has to be there **before going on**, or every command fails with
`Connection refused`:

```yaml
parameters:
  locals:
    gnusocial:
      cache:
        adapters:
          default: redis://127.0.0.1 # or redis:///run/redis/redis-server.sock, or filesystem to not use Redis
```

Then, as the user that owns the files, install the dependencies and create the tables and the first operator. It asks for
their password:

```sh
composer install --no-dev
php bin/console doctrine:schema:create
php bin/console doctrine:migrations:sync-metadata-storage
php bin/console doctrine:migrations:version --add --all --no-interaction
php bin/console app:populate_initial_values
bin/install_plugins.sh # Creates the keys for applications
php bin/console app:user --create=admin@example.net --operator administrator
```

The two about migrations say that the tables are already up to date, so that only later changes are applied when
[upgrading](../upgrading.md).

After changing `.env.local` or `social.local.yaml`, run `php bin/console cache:clear` and restart the queue. If that also
fails because the address of Redis was wrong, delete what's in `var/cache`.
