Logging
=======

`App\Core\Log` is a static wrapper around [Monolog](https://symfony.com/doc/current/logging.html), the logger of Symfony.

Commands also show what they log. How much depends on the number of `v` that are given to them, such as in
`bin/console messenger:consume high low -vv`, or on the `SHELL_VERBOSITY` environment variable:

| Option | `SHELL_VERBOSITY` | Minimum log level |
| --- | --- | --- |
| `-q` | `-1` | `ERROR` |
| | `0` | `WARNING` |
| `-v` | `1` | `NOTICE` |
| `-vv` | `2` | `INFO` |
| `-vvv` | `3` | `DEBUG` |

Log Levels
----------

GNU social supports the logging levels described by [RFC 5424](http://tools.ietf.org/html/rfc5424).

- **DEBUG** (100): Detailed debug information.

- **INFO** (200): Interesting events. Examples: User logs in, SQL logs.

- **NOTICE** (250): Normal but significant events.

- **WARNING** (300): Exceptional occurrences that are not errors. Examples:
  Use of deprecated APIs, poor use of an API, undesirable things that are not
  necessarily wrong.

- **ERROR** (400): Runtime errors that do not require immediate action but
  should typically be logged and monitored.

- **CRITICAL** (500): Critical conditions. Example: Application component
  unavailable, unexpected exception.

- **ALERT** (550): Action must be taken immediately. Example: Entire website
  down, database unavailable, etc. This should wake you up.

- **EMERGENCY** (600): Emergency: system is unusable.

Using
-----

`Log::level(string $message, array $context = []);`, where `level` is any of the above in lower case.

* The message MUST be a string or object implementing __toString().

* The message MAY contain placeholders in the form: {foo} where foo
will be replaced by the context data in key "foo".
 
* The context array can contain arbitrary data. The only assumption that
can be made by implementors is that if an Exception instance is given
to produce a stack trace, it MUST be in a key named "exception".

Where Logs are Stored
---------------------

| Environment | File | What's there |
| --- | --- | --- |
| `dev` | `var/log/dev.log` | Everything |
| `test` | `var/log/test.log` | Only when there's an `ERROR` or worse, along with what led to it |
| `prod` | `var/log/prod-YYYY-MM-DD.log` | The same, from `INFO`. The last 14 days are kept |

Pages that don't exist aren't errors. It's configured in `config/packages/monolog.yaml`.

Others may read them, so don't log passwords, tokens or what's in private notes.

Example usage
-------------

```php
Log::info('hello, world.');
// Using the logging context, allowing to pass an array of data along the record:
Log::info('Adding a new user', ['username' => 'Seldaek']);
```
