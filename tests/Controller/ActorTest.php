<?php

declare(strict_types = 1);

namespace App\Tests\Controller;

use App\Core\DB;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Model\Actor as ActorModel;

class ActorTest extends GNUsocialTestCase
{
    public function testPublicId()
    {
        $client = static::createClient();
        $client->disableReboot();
        $get = function (string $path, int $status = 200) use ($client): string {
            $client->request('GET', $path);
            while ($client->getResponse()->isRedirect()) {
                $client->followRedirect();
            }
            static::assertResponseStatusCodeSame($status, $path);
            return (string) $client->getResponse()->getContent(); // It is false for files
        };
        $user  = DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']);
        $actor = DB::findOneBy(Actor::class, ['id' => $user->getId()]);
        $uuid  = $actor->getUuid();
        $pages = ['', '/subscriptions', '/subscribers', '/favourites', '/reverse_favourites', '/pinned_notes', '/circles', '/bundles', '/collections', '/avatar/full'];
        $client->loginUser($user);
        foreach ($pages as $page) {
            $get("/actor/{$uuid}{$page}");
            $get("/actor/{$actor->getId()}{$page}", 404);
        }
        $get("/person/{$uuid}/settings");

        $json = ActorModel::jsonToType(ActorModel::toJson($actor));
        foreach (['id' => '', 'inbox' => '/inbox.json', 'outbox' => '/outbox.json', 'following' => '/subscriptions', 'followers' => '/subscribers', 'liked' => '/favourites', 'featured' => '/pinned_notes'] as $field => $end) {
            static::assertStringEndsWith("/actor/{$uuid}{$end}", $json->get($field), $field);
        }
        static::assertSame($actor->getId(), Explorer::getOneFromUri($actor->getUri())->getId());

        // Remote ones, in all the pages about them
        foreach ([Actor::PERSON => 'person', Actor::GROUP => 'group', Actor::BOT => 'person'] as $type => $path) {
            $remote = DB::findBy(Actor::class, ['is_local' => false, 'type' => $type === Actor::BOT ? Actor::PERSON : $type], limit: 1)[0];
            $remote->setType($type);
            DB::persist($remote);
            DB::flush();
            static::assertStringEndsWith("/actor/{$remote->getUuid()}", $remote->getUrl());
            static::assertStringContainsString("id='profile-{$remote->getUuid()}'", $get("/actor/{$remote->getUuid()}"));
            static::assertStringEndsWith("/{$path}/{$remote->getUuid()}", $client->getRequest()->getUri());
            $get("/actor/subscribe/{$remote->getUuid()}");
            $get("/actor/subscribe/{$remote->getId()}", 404);
        }
    }

    /**
     * Local actors from before there were UUIDs
     */
    public function testOldActors()
    {
        $client = static::createClient();
        $client->disableReboot();
        $actor = DB::findOneBy(Actor::class, ['nickname' => 'taken_user', 'is_local' => true]);
        $uuid  = $actor->getUuid();
        DB::persist($actor->setUuid(null));
        DB::flush();
        static::assertStringEndsWith("/actor/{$actor->getId()}", $actor->getUri());
        static::assertStringEndsWith("/actor/{$actor->getId()}/inbox.json", ActorModel::jsonToType(ActorModel::toJson($actor))->get('inbox'));
        static::assertSame($actor->getId(), Actor::getByLocalPath("/actor/{$actor->getId()}")?->getId());
        $client->request('GET', "/actor/{$actor->getId()}/subscribers");
        static::assertResponseIsSuccessful();
        $client->request('GET', "/actor/{$uuid}/subscribers");
        static::assertResponseStatusCodeSame(404);
    }
}
