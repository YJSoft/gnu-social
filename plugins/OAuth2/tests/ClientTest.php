<?php

declare(strict_types = 1);

namespace Plugin\OAuth2\tests;

use App\Util\GNUsocialTestCase;

class ClientTest extends GNUsocialTestCase
{
    private function register(array $params): array
    {
        $client = static::createClient();
        $client->request('POST', '/api/v1/apps', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode($params));
        return [$client->getResponse()->getStatusCode(), json_decode($client->getResponse()->getContent(), true)];
    }

    public function testRegister()
    {
        $valid          = ['client_name' => 'Test', 'redirect_uris' => "https://example.org/callback\nmyapp://oauth", 'scopes' => 'read write:statuses', 'website' => 'https://example.org'];
        [$status, $app] = $this->register($valid);
        static::assertSame(200, $status);
        static::assertSame('Test', $app['name']);
        static::assertSame("https://example.org/callback\nmyapp://oauth", $app['redirect_uri']);
        static::assertSame(['read', 'write:statuses'], $app['scopes']);
        static::assertSame($app['client_id'], $app['id']);
        static::assertSame(64, \strlen($app['client_secret']));
        static::assertSame(200, $this->register(['client_name' => 'Test', 'redirect_uris' => 'urn:ietf:wg:oauth:2.0:oob'])[0]);

        foreach ([
            ['redirect_uris' => null], ['redirect_uris'                            => ''], ['redirect_uris' => 'javascript:alert(1)'], ['redirect_uris' => 'nothing'],
            ['redirect_uris' => 'https://example.org/#fragment'], ['redirect_uris' => [['a']]],
            ['client_name' => null], ['client_name'                                => ' '], ['client_name' => ['a']], ['client_name' => str_repeat('a', 192)],
            ['scopes' => [['read']]], ['scopes'                                    => 'read everything'], ['scopes' => 'read; write'], ['website' => 'javascript:alert(1)'],
        ] as $invalid) {
            static::assertSame(422, $this->register([...$valid, ...$invalid])[0], json_encode($invalid));
        }
    }
}
