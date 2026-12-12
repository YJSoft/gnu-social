<?php

declare(strict_types = 1);

namespace Component\Collection\tests;

use App\Entity\Note;
use App\Core\DB;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Component\Circle\Entity\ActorCircle;
use Component\Posting\Posting;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class MetaCollectionsTest extends GNUsocialTestCase
{
    private function login(KernelBrowser $client, string $nickname): void
    {
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => $nickname]));
    }

    public function testCircles()
    {
        $client = static::createClient();
        $client->followRedirects();
        $user   = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $tagged = DB::findOneBy(Actor::class, ['nickname' => 'admin', 'is_local' => true]);
        $note   = Posting::storeLocalNote($tagged, 'a note for circles', 'text/plain', locale: 'en')[1];
        $this->login($client, 'some_user');

        // Create from the profile, adding that person
        $client->request('GET', '/@admin');
        static::assertResponseIsSuccessful();
        $form = $client->getCrawler()->selectButton('Create a new circle')->form();
        $client->submit($form, [$form->getName() . '[name]' => 'pals']);
        static::assertResponseIsSuccessful();
        $circle = DB::findOneBy(ActorCircle::class, ['tagger' => $user->getId(), 'tag' => 'pals']);
        foreach (["/circle/{$circle->getUuid()}", "/circle/actor/{$user->getPublicId()}/pals", '/circle/@some_user/pals'] as $url) {
            $client->request('GET', $url);
            static::assertResponseIsSuccessful($url);
            static::assertStringContainsString('admin', $client->getResponse()->getContent());
            $client->request('GET', "{$url}/feed");
            static::assertResponseIsSuccessful("{$url}/feed");
            static::assertSelectorTextContains('.notes', 'a note for circles');
        }
        static::assertSame([$tagged->getId()], array_map(fn (Actor $a) => $a->getId(), $circle->getSubscribedActors()));

        // Private
        $client->request('GET', '/@some_user/circles');
        $form = $client->getCrawler()->selectButton('Create a circle')->form();
        $name = $form->getName();
        $client->submit($form, ["{$name}[name]" => 'hidden', "{$name}[description]" => 'Those', "{$name}[private]" => true]);
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('.collections-list', 'hidden');
        $hidden = DB::findOneBy(ActorCircle::class, ['tagger' => $user->getId(), 'tag' => 'hidden']);
        static::assertTrue($hidden->getPrivate());

        // Others can look at the public ones, but not change them
        $this->login($client, 'admin');
        foreach (['/@some_user/circles', "/actor/{$user->getPublicId()}/circles"] as $url) {
            $client->request('GET', $url);
            static::assertResponseIsSuccessful($url);
            static::assertSelectorTextContains('.collections-list', 'pals');
            static::assertSelectorTextNotContains('.collections-list', 'hidden');
            static::assertSelectorNotExists('.collections-list form');
        }
        $client->request('GET', "/circle/{$hidden->getUuid()}");
        static::assertResponseStatusCodeSame(404);
    }

    public function testBundles()
    {
        $client = static::createClient();
        $client->followRedirects();
        $author = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $note   = Posting::storeLocalNote($author, 'a bundled note', 'text/plain', locale: 'en')[1];
        $this->login($client, 'some_user');
        $client->request('GET', "/object/note/{$note->getUuid()}");
        $form = $client->getCrawler()->selectButton('Create a new bundle')->form();
        $client->submit($form, [$form->getName() . '[name]' => 'Best ones']);
        static::assertResponseIsSuccessful();
        $client->request('GET', '/@some_user/bundles');
        $client->clickLink('Best ones');
        static::assertResponseIsSuccessful();
        static::assertSelectorTextContains('.notes', 'a bundled note');

        $client->request('GET', '/@some_user/bundles');
        $client->submitForm('Delete bundle');
        static::assertResponseIsSuccessful();
        static::assertSelectorTextNotContains('.collections-list', 'Best ones');
    }

    public function testAttachmentCollections()
    {
        $client = static::createClient();
        $client->followRedirects();
        $this->login($client, 'some_user');
        $link = DB::dql('select l from attachment_to_note l join attachment a with a.id = l.attachment_id where a.filename is not null')[0];
        $uuid = Note::uuidFromId($link->getNoteId());
        $client->request('GET', "/object/note/{$uuid}/attachment/{$link->getAttachmentId()}");
        static::assertResponseIsSuccessful();
        $form = $client->getCrawler()->selectButton('Create a new collection')->form();
        $client->submit($form, [$form->getName() . '[name]' => 'Pictures']);
        static::assertResponseIsSuccessful();
        $client->request('GET', '/@some_user/collections');
        $client->clickLink('Pictures');
        static::assertResponseIsSuccessful();
        static::assertSelectorNotExists('#empty-notes');
    }

    public function testSelfTags()
    {
        static::bootKernel();
        $actor = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $tags  = function () use ($actor) {
            DB::flush();
            $tags = array_map(fn ($t) => $t->getTag(), $actor->getSelfTags());
            sort($tags);
            return $tags;
        };
        $actor->setSelfTags(['one', '#two']);
        static::assertSame(['one', 'two'], $tags());
        $actor->setSelfTags(['two', 'three']);
        static::assertSame(['three', 'two'], $tags());
        $actor->addSelfTags(['two', 'four']);
        $actor->removeSelfTags(['three', 'missing']);
        static::assertSame(['four', 'two'], $tags());
    }
}
