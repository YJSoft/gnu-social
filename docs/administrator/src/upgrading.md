# Upgrading

Upgrading is strongly recommended to stay up to date with security fixes
and new features. Make a [backup](./backups.md) first.

As the user that owns the files:

```sh
git pull
composer install --no-dev
php bin/console doctrine:migrations:migrate
redis-cli flushdb # If that's the cache in use, as it has copies of what was in the database
php bin/console cache:clear
```

And then restart what keeps running the old code, as root:

```sh
systemctl restart php8.4-fpm social-worker
systemctl restart social-streaming # If you're using it
```

If `doctrine:migrations:migrate` tries to apply changes from before you installed the node, see the commands about
migrations in the [installation](./install/no_docker_shell.md#configuration).
