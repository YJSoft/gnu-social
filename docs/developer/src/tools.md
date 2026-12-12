Tools
=====

Without Docker
--------------

Everything is done with [Composer](https://getcomposer.org), `bin/console` and the tools that are in `vendor/bin`
after running `composer install` without `--no-dev`:

| Command | What it does |
| --- | --- |
| `bin/console list` | List the available commands. See the [Symfony Console reference](https://symfony.com/doc/current/console.html) |
| `bin/console app:events` | List the events and what handles each one |
| `bin/console app:user` | Create users, change their password, and so on |
| `bin/console app:install` | Create or upgrade the database. It can be run again |
| `bin/console app:config` | Show or change a setting |
| `bin/console debug:router` | List the routes |
| `bin/console doctrine:migrations:diff` | Create a migration after changing an entity |
| `bin/update_autocode` | Update the generated code of entities. It has to be run after changing `schemaDef` in a class that extends `Entity` |
| `vendor/bin/phpunit` | Run the [tests](./debugging.md) |
| `vendor/bin/php-cs-fixer fix` | Fix the coding style |
| `vendor/bin/phpstan analyse` | Look for errors without running the code |

With Docker
-----------

The `Makefile` has shortcuts that run those in the containers. Check it for an up to date list, but notable ones include:

 - `make up` and `make down` - Start and stop the containers
 - `make php-shell` - A shell in the PHP container, where you can run the commands above
 - `make psql-shell` - A PostgreSQL shell, if you need to edit the database contents manually
 - `make database-force-schema-update` - If some entity changed, add, remove or update the missing fields
 - `make update-autocode` - Run `bin/update_autocode`
 - `make test` - Run the tests
 - `make cs-fixer`, `make doc-check` and `make phpstan` - Run those tools

The last four use a separate group of containers, which are created when needed.

Pre Commit Hooks
----------------

A `git` `pre-commit` hook is provided, which gets installed when `composer install` is run. It runs, with Docker:

 - PHP Code Style fixer
 - PHP Documentation Checker
 - PHPStan

These can be disabled for a given commit by prepending the command with one of `SKIP_CS_FIX`, `SKIP_DOC_CHECK`,
`SKIP_PHPSTAN` or `SKIP_ALL`, to disable the corresponding step. For instance:

```sh
SKIP_PHPSTAN=1 git commit
```

These should be used sparingly, but they're useful for work in progress commits, when rebasing, and if you don't use
Docker.

This documentation
------------------

Each folder in `docs` with a `book.toml` is a book, made with [mdBook](https://rust-lang.github.io/mdBook/). With it
installed, this builds all of them, and fails if there's a link to something that doesn't exist:

```sh
python3 docs/build.py /tmp/site/gnu-social
```

Translations are in a folder with the code of the language, such as `docs/ko`, with an `index.toml` for what's around the
books. Those and their pages have to be called as the ones in English, so that the menu at the top of each page can change
the language. Building them tells which pages are missing, for which the menu goes to the start of the book. Add the
identifier in English to the titles that are linked from elsewhere, such as `{#web-server}`, as otherwise it depends on
their text.

It's published by GitHub when something in `docs` changes in the `v3` branch.
