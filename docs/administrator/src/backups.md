# Backups

There is no built-in system for doing backups in GNU social. These are what you need to keep:

 - The database: `pg_dump --format=custom social > social.dump`, or `mariadb-dump social > social.sql`
 - `file`, with what people uploaded and the keys for applications
 - `.env.local` and `social.local.yaml`, with the configuration. They have passwords and keys, so keep them private

The keys that other servers use to identify yours are in the database, and some others are derived from `APP_SECRET`, so a
node that's restored without them isn't the same one.

Redis only has copies, so it doesn't need a backup. Empty it with `redis-cli flushdb` after restoring one.
