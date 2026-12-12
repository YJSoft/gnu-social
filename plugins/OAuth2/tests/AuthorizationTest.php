<?php

declare(strict_types = 1);

namespace Plugin\OAuth2\tests;

use App\Core\DB;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\GNUsocialTestCase;
use App\Util\TemporaryFile;
use Plugin\OAuth2\Entity;
use Plugin\OAuth2\OAuth2;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class AuthorizationTest extends GNUsocialTestCase
{
    private static function token(KernelBrowser $client, array $args): array
    {
        $client->request('POST', '/oauth/token', $args);
        return [$client->getResponse()->getStatusCode(), json_decode($client->getResponse()->getContent(), true)];
    }

    public function testAuthorize()
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->request('GET', '/feed/public');
        openssl_pkey_export(openssl_pkey_new(), $pem);
        $key = new TemporaryFile();
        $key->write($pem);
        chmod($key->getRealPath(), 0600);
        $old = Common::config('oauth2', 'private_key');
        Common::setConfig('oauth2', 'private_key', $key->getRealPath(), transient: true);
        $server = new ReflectionProperty(OAuth2::class, 'authorization_server');
        $server->setValue(null, null);

        $id     = str_repeat('a', 64); // As long as those we generate
        $secret = str_repeat('b', 64);
        try {
            $app = Entity\Client::create([
                'id'            => $id, 'secret' => $secret, 'active' => true, 'plain_pcke' => false, 'is_confidential' => true,
                'redirect_uris' => 'https://example.org/callback myapp://oauth', 'grants' => 'authorization_code', 'scopes' => 'read write', 'client_name' => 'Test',
            ]);
            DB::persist($app);
            DB::flush();

            $query = ['response_type' => 'code', 'client_id' => $id, 'redirect_uri' => 'myapp://oauth', 'scope' => 'read write', 'state' => 'xyz'];
            $user  = DB::findOneBy(LocalUser::class, ['nickname' => 'taken_user']);
            $client->loginUser($user);
            $client->request('GET', '/oauth/authorize', [...$query, 'client_id' => 'other']);
            static::assertResponseStatusCodeSame(401);
            $client->request('GET', '/oauth/authorize', [...$query, 'redirect_uri' => 'https://evil.example.org/']);
            static::assertResponseStatusCodeSame(401);
            // More than what it was registered with
            $client->request('GET', '/oauth/authorize', [...$query, 'scope' => 'read follow']);
            static::assertStringContainsString('error=invalid_scope', $client->getResponse()->headers->get('location'));

            // Nothing is given until the person accepts
            $crawler = $client->request('GET', '/oauth/authorize', $query);
            static::assertResponseStatusCodeSame(200);
            static::assertStringContainsString("form-action 'self' myapp:;", $client->getResponse()->headers->get('Content-Security-Policy'));
            static::assertCount(2, $crawler->filter('.oauth2-scopes li'));
            static::assertSame(0, DB::count(Entity\AuthCode::class, ['client_id' => $id]));
            $client->request('POST', '/oauth/authorize?' . http_build_query($query), ['allow_application' => '']);
            static::assertSame(0, DB::count(Entity\AuthCode::class, ['client_id' => $id])); // @phpstan-ignore staticMethod.alreadyNarrowedType
            $client->submit($crawler->selectButton('Deny')->form());
            static::assertStringContainsString('error=access_denied', $client->getResponse()->headers->get('location'));
            static::assertSame(0, DB::count(Entity\AuthCode::class, ['client_id' => $id]));

            $crawler = $client->request('GET', '/oauth/authorize', $query);
            $client->submit($crawler->selectButton('Allow')->form());
            static::assertResponseStatusCodeSame(302);
            $location = $client->getResponse()->headers->get('location');
            static::assertStringStartsWith('myapp://oauth?', $location);
            parse_str(parse_url($location, \PHP_URL_QUERY), $result);
            static::assertSame('xyz', $result['state']);

            $args = ['grant_type' => 'authorization_code', 'client_id' => $id, 'client_secret' => $secret, 'redirect_uri' => 'myapp://oauth', 'code' => $result['code']];
            static::assertSame(401, self::token($client, [...$args, 'client_secret' => 'wrong'])[0]);
            static::assertNotSame(200, self::token($client, [...$args, 'redirect_uri' => 'https://example.org/callback'])[0]);
            [$status, $token] = self::token($client, $args);
            static::assertSame(200, $status, json_encode($token));
            static::assertSame('Bearer', $token['token_type']);
            static::assertSame($user->getActor()->getUri(), $token['me']);
            $stored = DB::findOneBy(Entity\AccessToken::class, ['id' => $token['access_token']]);
            static::assertSame([$user->getId(), 'read write', false], [$stored->getUserId(), $stored->getTokenScopes(), $stored->getRevoked()]);

            // Codes can only be used once
            static::assertNotSame(200, self::token($client, $args)[0]);

            // Refreshing replaces both tokens
            $args           = ['grant_type' => 'refresh_token', 'client_id' => $id, 'client_secret' => $secret, 'refresh_token' => $token['refresh_token']];
            [$status, $new] = self::token($client, $args);
            static::assertSame(200, $status, json_encode($token));
            static::assertNotSame($token['access_token'], $new['access_token']);
            static::assertTrue(DB::findOneBy(Entity\AccessToken::class, ['id' => $token['access_token']])->getRevoked());
            static::assertNotSame(200, self::token($client, $args)[0]);

            // On behalf of no one
            $credentials   = ['client_id' => $id, 'client_secret' => $secret];
            [$status, $of] = self::token($client, ['grant_type' => 'client_credentials', 'scope' => 'read', ...$credentials]);
            static::assertSame([200, null, 'read'], [$status, $of['me'], $of['scope']]);

            $verify = function (string $token) use ($client): array {
                $client->request('GET', '/api/v1/apps/verify_credentials', server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"]);
                return [$client->getResponse()->getStatusCode(), json_decode($client->getResponse()->getContent(), true)['name'] ?? null];
            };
            static::assertSame([200, 'Test'], $verify($new['access_token']));
            static::assertSame([200, 'Test'], $verify($of['access_token']));
            static::assertSame(401, $verify($token['access_token'])[0]);

            $client->request('POST', '/oauth/revoke', ['token' => $new['access_token'], ...$credentials, 'client_secret' => 'wrong']);
            static::assertResponseStatusCodeSame(403);
            $client->request('POST', '/oauth/revoke', ['token' => $new['access_token'], ...$credentials]);
            static::assertResponseStatusCodeSame(200);
            static::assertSame(401, $verify($new['access_token'])[0]);
            static::assertNotSame(200, self::token($client, [...$args, 'refresh_token' => $new['refresh_token']])[0]);

            // The client isn't changed by any of this
            static::assertSame('https://example.org/callback myapp://oauth', DB::findOneBy(Entity\Client::class, ['id' => $id])->getRedirectUris());
        } finally {
            Common::setConfig('oauth2', 'private_key', $old, transient: true);
            $server->setValue(null, null);
        }
    }
}
