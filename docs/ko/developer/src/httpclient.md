# HTTP 클라이언트

HTTP 요청을 보내야 할 때가 있습니다. [Symfony HTTP](https://symfony.com/doc/current/http_client.html#basic-usage)를 감싼 정적 래퍼가
있습니다.

`HTTPClient::get($url)`처럼 `App\Core\HTTPClient::{METHOD}(string $url, array $options): ResponseInterface`를 부르면 됩니다. `$options`는
[Symfony 문서](https://symfony.com/doc/current/reference/configuration/framework.html#http-client)에 자세히 나와 있습니다.

주소는 누구에게서나 올 수 있으므로 내부 네트워크에는 접속하지 않습니다. 기본으로 아무것도 받지 못하면 5초, 전체로는 15초를 기다립니다.
`config/packages/framework.yaml`을 참고하세요. 당장 필요하지 않은 일은 [큐](./queue.md)에서 하세요.

HTTP 클라이언트는 [게으르게](https://en.wikipedia.org/wiki/Lazy_evaluation) 동작하므로
[네트워크 오류](https://symfony.com/doc/current/http_client.html#dealing-with-network-errors)를 꼭 염두에 두어야 합니다. 오류는 요청을 보낼
때가 아니라 응답을 읽을 때 던져집니다.

이 동작을 고려해야 하는 예는 다음과 같습니다.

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

받은 것으로 무언가를 하기 전에 크기를 확인하세요.

응답에서 무엇을 얻을 수 있는지는 [여기](https://symfony.com/doc/current/http_client.html#processing-responses)에 있습니다.
