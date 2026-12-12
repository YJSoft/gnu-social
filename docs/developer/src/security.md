# Security

## Validate vs Sanitize
You're probably already familiar with the old saying "Never trust your users
input", if not, you're now.

Sadly, that often worries developers so much that they will _sanitize_ every
single user input before storing it. That's, to our eyes, a bad practice.
You shouldn't trust your users, but that should never lead you to break [data integrity](https://en.wikipedia.org/wiki/Data_integrity).

Instead of sanitize before store, you should _validate_ if the input makes sense,
and tell your client if it isn't.

## Sanitize before spitting out

If a user inputs a string containing HTML tags, you shouldn't strip them out
before storing. Depending on the context, you should sanitize it before
outputting. For that you can call `App\Util\HTML::sanitize($html)`, which leaves the tags and attributes that are
harmless. In templates, variables are escaped unless you use `raw`.

## Generating tokens and confirmation codes

Anything that gives access to something, like a token, has to be impossible to guess. Use
`random_bytes`, never `mt_rand`, `uniqid` or hashes of something known:

```php
$token = bin2hex(random_bytes(32));
```

If someone has to read or type it, use a short code with an alphabet without ambiguous characters:

```php
$alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
$code     = '';
for ($i = 0; $i < 10; ++$i) {
    $code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
}
```

As these are easier to guess, make them expire and limit the attempts.

Compare them with `hash_equals($known, $given)` rather than `===`, as the time that the later takes
tells how much of it is right. If caching them, remember to check the given one against what's cached.
