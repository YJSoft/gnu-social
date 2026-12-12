<?php

declare(strict_types = 1);

namespace Plugin\OAuth2\tests;

use App\Core\DB;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Plugin\OAuth2\Entity;

class ApplicationsTest extends GNUsocialTestCase
{
    public function testManage()
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = DB::findOneBy(LocalUser::class, ['nickname' => 'taken_user']);
        $client->loginUser($user);

        $args = fn (array $fields) => array_combine(array_map(fn (string $name) => "save_application[{$name}]", array_keys($fields)), $fields);

        $crawler = $client->request('GET', '/settings/applications/new');
        static::assertResponseIsSuccessful();
        $crawler = $client->submit($crawler->selectButton('Create')->form(), $args(['client_name' => 'Mine', 'redirect_uris' => 'javascript:alert(1)']));
        static::assertResponseStatusCodeSame(422);
        static::assertSame(['These need to be one or more addresses, such as https://example.com/callback'], $crawler->filter('.form-error')->each(fn ($node) => $node->text()));
        $client->submit($crawler->selectButton('Create')->form(), $args(['client_name' => 'Mine', 'website' => 'https://example.org', 'redirect_uris' => "https://example.org/a\r\nmyapp://b"]));
        static::assertResponseRedirects();
        $app = DB::findOneBy(Entity\Client::class, ['client_name' => 'Mine']);
        static::assertSame([$user->getId(), 'read', 'https://example.org/a myapp://b'], [$app->getActorId(), $app->getScopes(), $app->getRedirectUris()]);

        $path    = "/settings/applications/{$app->getId()}";
        $crawler = $client->followRedirect();
        $token   = $app->ownToken()->getId();
        static::assertStringContainsString($token, $crawler->filter('.oauth2-credentials')->text());
        static::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));

        $client->submit($crawler->selectButton('Save changes')->form(), $args(['client_name' => 'Renamed']));
        static::assertResponseRedirects($path);
        static::assertSame('Renamed', DB::findOneBy(Entity\Client::class, ['id' => $app->getId()])->getName());

        $client->submit($client->followRedirect()->selectButton('Regenerate access token')->form());
        static::assertResponseRedirects($path);
        static::assertNotSame($token, $app->ownToken()->getId());
        static::assertTrue(DB::findOneBy(Entity\AccessToken::class, ['id' => $token])->getRevoked());

        // It's listed, both as created and as having access
        $settings = "/person/{$user->getActor()->getPublicId()}/settings";
        $crawler  = $client->request('GET', $settings);
        static::assertResponseIsSuccessful();
        static::assertCount(2, $crawler->filter('.oauth2-settings strong')->reduce(fn ($node) => $node->text() === 'Renamed'));
        $crawler = $client->request('GET', "{$path}/revoke");
        $client->submit($crawler->selectButton('Remove access')->form());
        static::assertResponseRedirects();
        static::assertNull($app->ownToken());
        $client->request('GET', "{$path}/revoke");
        static::assertResponseStatusCodeSame(404);

        // Only who created it can see it
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'form_personal_info_test_user']));
        $client->request('GET', $path);
        static::assertResponseStatusCodeSame(404);

        $client->loginUser($user);
        $client->submit($client->request('GET', $path)->selectButton('Delete application')->form());
        static::assertResponseRedirects();
        static::assertSame(0, DB::count(Entity\Client::class, ['id' => $app->getId()]));
    }
}
