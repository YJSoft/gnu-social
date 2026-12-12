<?php

declare(strict_types = 1);

namespace App\Tests\Controller;

use App\Core\ActorLocalRoles;
use App\Core\DB;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;
use Jchook\AssertThrows\AssertThrows;

class PermissionsTest extends GNUsocialTestCase
{
    use AssertThrows;

    protected function tearDown(): void
    {
        Common::setConfig('site', 'private', false, transient: true);
        Common::setConfig('new_users', 'can_participate', true, transient: true);
        parent::tearDown();
    }

    public function testPrivateSite()
    {
        $client = static::createClient();
        $client->disableReboot();
        Common::setConfig('site', 'private', true, transient: true);
        static::assertSame(VisibilityScope::LOCAL, Posting::defaultScope());

        $client->request('GET', '/feed/public', server: ['HTTP_ACCEPT' => 'text/html']);
        static::assertResponseRedirects();
        static::assertStringContainsString('/main/login?next=', $client->getResponse()->headers->get('location'));
        $client->followRedirect();
        static::assertResponseIsSuccessful();
        $client->request('GET', '/feed/public', server: ['HTTP_ACCEPT' => 'application/json']);
        static::assertResponseStatusCodeSame(403);

        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'admin']));
        $client->request('GET', '/feed/public', server: ['HTTP_ACCEPT' => 'text/html']);
        static::assertResponseIsSuccessful();
    }

    public function testNeedsApproval()
    {
        $client = static::createClient();
        $client->disableReboot();
        Common::setConfig('new_users', 'can_participate', false, transient: true);
        $client->request('GET', '/main/register');
        $client->submitForm('Register', [
            'register[nickname]'         => 'unapproved_user',
            'register[email]'            => 'unapproved_user@provider.any',
            'register[password][first]'  => 'some password',
            'register[password][second]' => 'some password',
        ]);
        static::assertResponseRedirects();

        $actor = DB::findOneBy(Actor::class, ['nickname' => 'unapproved_user']);
        static::assertFalse($actor->canParticipate());
        static::assertThrows(ClientException::class, fn () => Posting::storeLocalNote($actor, 'hello', 'text/plain'));
        $actor->setRoles($actor->getRoles() | ActorLocalRoles::PARTICIPANT);
        [, $note] = Posting::storeLocalNote($actor, 'hello', 'text/plain');
        static::assertSame(VisibilityScope::EVERYWHERE, $note->getScope());
    }
}
