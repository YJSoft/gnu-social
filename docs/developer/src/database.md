Database
========

GNU social has to store a large collection of data for
rapid search and retrieval.

The database is PostgreSQL. Others aren't supported, as the code
relies on knowing the identifier of an entity before it's stored,
which comes from a sequence.

The storage is interfaced using an [Object-Relational
Mapper (ORM)](https://en.wikipedia.org/wiki/Object%E2%80%93relational_mapping)
paradigm.
As the term ORM already hints at, this allows to
simplify the translation between database rows and the
PHP object model.


Transactions
------------
An _EntityManager_ and the underlying _UnitOfWork_
employ a strategy called [transactional write-behind](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/architecture.html#transactional-write-behind)
that delays the execution of SQL statements in order to
execute them in the most efficient way and at the end
of a transaction so that all write locks are quickly
released. You should see Doctrine as a tool to
synchronize your in-memory objects with the database
in well defined [units of work](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/architecture.html#the-unit-of-work).
Work with your objects and modify them as usual. For
the most part, Doctrine ORM already takes care of proper [transaction demarcation](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/transactions-and-concurrency.html#transaction-demarcation)
for you: All the write operations (INSERT/UPDATE/DELETE)
are queued until `EntityManager#flush()` is invoked which
wraps all of these changes in a single transaction.

Declaring an Entity
-------------------

Each table is a class that extends `App\Core\Entity`, in the `Entity` folder of the core or of a module. Its `schemaDef`
describes the table:

```php
<?php

namespace Plugin\Favourite\Entity;

use App\Core\Entity;

class NoteFavourite extends Entity
{
    // {{{ Autocode
    // }}} Autocode

    public static function schemaDef(): array
    {
        return [
            'name'   => 'note_favourite',
            'fields' => [
                'note_id'  => ['type' => 'int', 'foreign key' => true, 'target' => 'App\Entity\Note.id', 'multiplicity' => 'one to one', 'not null' => true, 'description' => 'note that is the favorite of'],
                'actor_id' => ['type' => 'int', 'foreign key' => true, 'target' => 'App\Entity\Actor.id', 'multiplicity' => 'one to one', 'not null' => true, 'description' => 'actor who favourited this note'],
                'created'  => ['type' => 'datetime', 'not null' => true, 'description' => 'date this record was created'],
                'modified' => ['type' => 'timestamp', 'not null' => true, 'description' => 'date this record was modified'],
            ],
            'primary key' => ['note_id', 'actor_id'],
            'indexes'     => [
                'fave_note_id_idx' => ['note_id'],
            ],
        ];
    }
}
```

`bin/update_autocode` writes the properties, getters and setters between the two `Autocode` lines. Run it again after
changing the fields, and don't edit what's there.

Then, create a migration in `migrations`, so that whoever has an older database gets the change when upgrading:

```sh
bin/console doctrine:migrations:diff
bin/console doctrine:migrations:migrate
```

Check it before committing, as it may also include unrelated differences.

Retrieving an entity
--------------------

`App\Core\DB` has the functions of the entity manager, and some others. Tables can be given either by class or by name:

```php
use App\Core\DB;
use App\Util\Exception\DuplicateFoundException;
use App\Util\Exception\NotFoundException;

// By primary key, or null
$favourite = NoteFavourite::getByPK(['note_id' => $note->getId(), 'actor_id' => $actor->getId()]);

// Exactly one
try {
    $user = DB::findOneBy(LocalUser::class, ['nickname' => $nickname]);
} catch (NotFoundException) {
    // Not found. With `return_null: true`, it'd be null instead
} catch (DuplicateFoundException) {
    // Integrity compromised
}

// Any number of them
$favourites = DB::findBy(NoteFavourite::class, ['actor_id' => $actor->getId()], order_by: ['created' => 'DESC'], limit: 10);
$count      = DB::count(NoteFavourite::class, ['note_id' => $note->getId()]);
```

Creating an Entity
------------------

```php
DB::persist(NoteFavourite::create(['note_id' => $note->getId(), 'actor_id' => $actor->getId()]));
DB::flush();
```

`created` and `modified` are filled in. Nothing is written until `DB::flush()`. Controllers have to call it, and the
handlers of events should leave it to whoever emitted them, unless the documentation of the event says otherwise.

If something fails while writing, the entity manager can't be used any more in that request. When there are several things
that have to be written together, use `DB::wrapInTransaction(fn () => …)`.

Deleting an Entity
------------------

```php
DB::remove($favourite);
DB::flush();

DB::removeBy(NoteFavourite::class, ['note_id' => $note->getId()]);
```

Querying the database
---------------------

When that isn't enough to satisfy your needs, you can resort to the [Doctrine Query
Language](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/dql-doctrine-query-language.html),
which has been extended so you can use table names rather than class names:

```php
$notes = DB::dql('select n from note n join note_favourite f with n.id = f.note_id where f.actor_id = :actor_id', ['actor_id' => $actor->getId()], ['limit' => 10]);
```

or to the [QueryBuilder](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/query-builder.html#the-querybuilder),
with `DB::createQueryBuilder()`. The last resort is `DB::sql()`, with which you have to make sure that it works in both
databases.

**Always pass the values as parameters**, never as part of the query.

To show lists of notes, use `Component\Collection\Util\Controller\FeedController`, which takes care of the pages and of not
showing anyone what they shouldn't see.
