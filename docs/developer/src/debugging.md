Debugging and Testing
=====================

Testing
-------

GNU social isn't too big or hard to understand, but remember that
events are asynchronous and every handler must take care not to
interfere with core and other plugins normal behaviours.

We encourage [Test-driven development](https://en.wikipedia.org/wiki/Test-driven_development),
as it helps preventing regressions and unexpected behaviour.

To run GNU social's tests with Docker you can execute:

```sh
make test
```

Without it, create `.env.test.local` with the `DATABASE_URL` of a database that's only for this, in PostgreSQL. It's created
if it doesn't exist, and what the tests do in it is undone when they end. Delete it after changing an entity, so that it's
created again. Then:

```sh
vendor/bin/phpunit
vendor/bin/phpunit components/Posting/tests   # Only some of them
vendor/bin/phpunit --filter testSomething
```

They're in `tests` and in the `tests` folder of each module. Some depend on what others did before, so if one fails on its
own, try running all of them.

To write your own, extend `App\Util\GNUsocialTestCase`:

```php
class SomethingTest extends GNUsocialTestCase
{
    public function testPage()
    {
        $client = static::createClient();
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']));
        $client->request('GET', '/feed/home');
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('h1', 'Home');
    }
}
```

`createClient()` is only needed to make requests. To use the services without it, call `parent::bootKernel()`. The users that
exist are in `tests/fixtures`.

As the test framework we adopted PHPUnit, you have a list of possible assertions
in [PHPUnit Manual](https://docs.phpunit.de/en/11.5/assertions.html).

Continuous Integration
----------------------

Every commit that is pushed, in any branch, is checked by [GitHub Actions](https://github.com/YJSoft/gnu-social/actions):

| Workflow | What it does |
| --- | --- |
| `tests.yml` | Static analysis: the syntax, PHPStan, the coding style, the templates, the configuration, the shell scripts and known vulnerabilities in the dependencies. And the tests, with the oldest and newest versions of PHP, several of PostgreSQL, and with and without Redis |
| `docker.yml` | Installs it with docker as `bin/configure` does, uses it and upgrades it. The same with the image that has everything, which is then published in [GitHub Packages](https://github.com/YJSoft/gnu-social/pkgs/container/gnu-social), only for `v3`. And runs the tests in the containers for development |
| `packages.yml` | Makes the packages for Debian 12, Debian 13 and Arch Linux, and installs, uses, upgrades and removes them. And makes a repository for `apt` with a temporary key and installs from it |
| `pages.yml` | When `packages.yml` ends, publishes this documentation and the repository for `apt`, only for `v3` |

The repository is signed with the key in the `APT_SIGNING_KEY` secret of the `github-pages` environment. If it's replaced,
everyone who uses the repository has to download the new one.

The installations are checked by `tests/smoke.py`, which logs in, posts a note with a photo and asks for what other
servers do. To try it with your own, use one that's only for tests:

```sh
tests/smoke.py https://localhost --user admin --password something
```

Debugging
---------

With `APP_ENV=dev` in `.env.local`, errors are shown along with where they happened, changes in the code and in templates are
used right away, and there's a bar with the queries, events and logs of each page. Never use it in a node that others can
reach.

Because we are using Symfony, we recall that a useful tool for debugging
is [Symfony's VarDumper component](https://symfony.com/doc/current/components/var_dumper.html),
as a more friendly alternative to PHP's `var_dump` and `print_r`. `dd($variable)` shows it and stops.

In any environment, look at the [logs](./log.md).
