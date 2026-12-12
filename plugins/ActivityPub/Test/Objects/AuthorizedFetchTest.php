<?php

declare(strict_types = 1);

namespace Plugin\ActivityPub\Test\Objects;

use App\Core\DB;
use App\Core\HTTPClient;
use App\Entity\Actor;
use App\Util\GNUsocialTestCase;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\HTTPSignature;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class AuthorizedFetchTest extends GNUsocialTestCase
{
    /**
     * Acts as a server which, as Mastodon with authorized fetch enabled, requires a signature in all requests
     */
    public function testSignedRequests()
    {
        static::bootKernel();
        $actor    = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $key      = ActivitypubRsa::getByActor($actor)->getPublicKey();
        $requests = [];
        $server   = new MockHttpClient(function (string $method, string $url, array $options) use ($key, $actor, &$requests) {
            $parts   = parse_url($url);
            $headers = [];
            foreach ($options['headers'] as $header) {
                [$name, $value]                     = explode(': ', $header, 2);
                $headers[mb_strtolower($name)] = $value;
            }
            $signed     = isset($headers['signature']);
            $requests[] = [$signed, $url];
            if (!$signed) {
                return new MockResponse('{"error":"Request not signed"}', ['http_code' => 401]);
            }
            $signature = HTTPSignature::parseSignatureHeader($headers['signature']);
            static::assertSame($actor->getUri() . '#public-key', $signature['keyId']);
            // Independently of our own implementation
            $string = implode("\n", array_map(fn (string $h) => "{$h}: " . match ($h) {
                '(request-target)' => 'get ' . $parts['path'] . (isset($parts['query']) ? "?{$parts['query']}" : ''),
                'host'             => $parts['host'],
                default            => $headers[$h],
            }, explode(' ', $signature['headers'])));
            static::assertSame(1, openssl_verify($string, base64_decode($signature['signature']), $key, \OPENSSL_ALGO_SHA256), $url);
            return $parts['path'] === '/old'
                ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://other.example.org/new?a=b', 'response_headers' => ['location' => 'https://other.example.org/new?a=b']])
                : new MockResponse('{"ok":true}');
        });

        $property = new ReflectionProperty(HTTPClient::class, 'client');
        $old      = $property->getValue();
        $property->setValue(null, $server);
        try {
            $response = Explorer::get('https://example.org/users/a/outbox?page=true', $actor);
            static::assertSame('{"ok":true}', $response->getContent());
            $response = Explorer::get('https://example.org/old', $actor);
            static::assertSame('{"ok":true}', $response->getContent());
            static::assertSame([
                [true, 'https://example.org/users/a/outbox?page=true'],
                [true, 'https://example.org/old'],
                [true, 'https://other.example.org/new?a=b'],
            ], $requests);
        } finally {
            $property->setValue(null, $old);
        }
    }

    public function testParseSignatureHeader()
    {
        static::assertSame(
            ['keyId' => 'https://example.org/actor#main-key', 'algorithm' => 'hs2019', 'created' => '1402170695', 'headers' => '(request-target) (created) host', 'signature' => 'YWJj=='],
            HTTPSignature::parseSignatureHeader('keyId="https://example.org/actor#main-key",algorithm="hs2019", created=1402170695,headers="(request-target) (created) host",signature="YWJj=="'),
        );
    }
}
