# Upgrading

Upgrading is strongly recommended to stay up to date with security fixes
and new features. Make a [backup](./backups.md) first.

With the [packages](./install/packages.md#upgrading), the [docker image](./install/docker_image.md#upgrading) and
[docker from the code](./install/docker_shell.md#upgrading) it's different.
Otherwise, as the user that owns the files:

```sh
git pull
composer install --no-dev
php bin/console cache:clear
php bin/console app:install # Upgrades the database and empties the cache
```

And then restart what keeps running the old code, as root:

```sh
systemctl restart php8.4-fpm social-worker
systemctl restart social-streaming # If you're using it
```

Versions before December 2026 needed the `vips` module of PHP. Now it's `ffi`, which has to be
[enabled for PHP-FPM](./install/no_docker_shell.md#php-modules).

If `app:install` tries to apply changes from before you installed the node, say that they're already there with
`php bin/console doctrine:migrations:sync-metadata-storage` and `php bin/console doctrine:migrations:version --add --all`.
