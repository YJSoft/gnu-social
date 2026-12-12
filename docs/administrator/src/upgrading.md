# Upgrading

Upgrading is strongly recommended to stay up to date with security fixes
and new features. For instructions on how to upgrade GNU social code,
please see the UPGRADE file.

After updating the code, update the database and restart the queue worker:

```
php bin/console doctrine:migrations:migrate
redis-cli flushdb # If that's the cache in use, as it has copies of what was in the database
php bin/console cache:clear
systemctl restart social-worker
```

Make a [backup](backups.md) first.
