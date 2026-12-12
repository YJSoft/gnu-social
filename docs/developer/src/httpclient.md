# HTTP Client
It is sometimes necessary to perform HTTP requests. We simply have a static wrapper
around [Symfony HTTP](https://symfony.com/doc/current/http_client.html#basic-usage).

You can do `App\Core\HTTPClient::{METHOD}(string $url, array $options): ResponseInterface`, such as `HTTPClient::get($url)`.
The `$options` are elaborated in [Symfony Doc](https://symfony.com/doc/current/reference/configuration/framework.html#http-client).

Addresses may come from anyone, so it refuses to connect to the internal network. By default it waits for 5 seconds without
receiving anything, and for 15 in total, see `config/packages/framework.yaml`. Anything that isn't needed right away should
be done in a [queue](./queue.md).

Please note that the HTTP Client is [lazy](https://en.wikipedia.org/wiki/Lazy_evaluation),
which makes it very important to bear in mind [Network Errors](https://symfony.com/doc/current/http_client.html#dealing-with-network-errors).
They're thrown when reading the response, not when making the request.

An example where this behaviour has to be considered:

```php
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

if (!Common::isValidHttpUrl($url)) {
    throw new InvalidArgumentException();
}
try {
    $response = HTTPClient::get($url, ['headers' => ['Accept' => 'application/json']]);
    $data     = $response->toArray(); // Throws if the status isn't 2xx, or if it isn't JSON
    $url      = HTTPClient::getEffectiveUrl($response); // The last one, after following redirects
} catch (ExceptionInterface $e) {
    Log::info("Couldn't fetch {$url}: {$e->getMessage()}");
}
```

Check the size of what you get before doing anything with it.

What you can take from Responses is specified [here](https://symfony.com/doc/current/http_client.html#processing-responses).
