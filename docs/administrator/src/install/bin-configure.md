`bin/configure` asks for the settings of the node and writes them in
`.env.local`, `social.local.yaml` and, if using any docker service, in `docker-compose.yaml` and the
`docker` folder. It can be run again: the passwords are kept, and so is `social.local.yaml` if it exists. It asks for:

 - Which services should be handled by docker: all (`docker`), some (`mixed`) or none (`external`)
 - The name of the database. If it isn't handled by docker, its address in the form
   `postgresql://user:password@host:5432/name?serverVersion=17`
 - The domain, and optionally a subdomain. **It can't be changed later**, since other
   servers identify users by it
 - Whether to get a certificate from Let's Encrypt, and the email address to register it with.
   Otherwise, a self signed certificate is created
 - The ports to use
 - The name of the node, and who can see it and register (the site profile)
 - The mail server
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

The remaining settings are in `social.local.yaml` and in *Site settings*, in the menu of operators. See
[Configuration](../configuration.md).

`serverVersion` is the version of PostgreSQL. Without it, every command has to connect to the database to find out.

The cache is kept in files. To use Redis, which is faster, set its address in `social.local.yaml`, with the number of a
database that nothing else uses:

```yaml
parameters:
  locals:
    gnusocial:
      cache:
        adapters:
          default: redis://127.0.0.1/1 # or redis:///run/redis/redis-server.sock?database=1
```

Then, as the user that owns the files, install the dependencies and create the tables and the first operator. It asks for
their password:

```sh
composer install --no-dev
php bin/console app:install --operator=administrator --email=admin@example.net
```

After changing `.env.local` or `social.local.yaml`, run `php bin/console cache:clear` and restart the queue. If that also
fails because what was there before was wrong, delete what's in `var/cache`. Settings can also be changed with a command:

```sh
php bin/console app:config site name            # Show it
php bin/console app:config site name "My node"  # Change it
```
