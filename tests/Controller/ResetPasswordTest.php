<?php

declare(strict_types = 1);

namespace App\Tests\Controller;

use App\Core\DB;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\GNUsocialTestCase;

class ResetPasswordTest extends GNUsocialTestCase
{
    protected function tearDown(): void
    {
        Common::setConfig('site', 'use_email', false, transient: true);
        parent::tearDown();
    }

    private static function lastEmail($client): string
    {
        $messages = $client->getContainer()->get('mailer.message_logger_listener')->getEvents()->getMessages();
        static::assertCount(1, $messages);
        return $messages[0]->getTextBody();
    }

    public function testDisabled()
    {
        static::bootKernel();
        $client = static::createClient();
        $client->request('GET', '/main/recover-password');
        static::assertResponseStatusCodeSame(501);
    }

    public function testReset()
    {
        $client = static::createClient();
        $client->disableReboot();
        Common::setConfig('site', 'use_email', true, transient: true);
        $client->request('GET', '/main/recover-password');
        static::assertResponseIsSuccessful();
        $client->submitForm('Send password reset email', ['password_reset_request[email]' => 'someone_unknown@provider.any']);
        static::assertResponseRedirects('/main/check-email'); // Same as for existing users

        $client->request('GET', '/main/recover-password');
        $client->submitForm('Send password reset email', ['password_reset_request[email]' => 'local_user_test_user@provider.any']);
        static::assertResponseRedirects('/main/check-email');
        static::assertSame(1, preg_match('#https?://[^/\s]+(/main/recover-password/\S+)#', self::lastEmail($client), $matches));

        $client->request('GET', $matches[1]);
        static::assertResponseRedirects('/main/reset-password');
        $client->followRedirect();
        static::assertResponseIsSuccessful();
        $client->submitForm('Change password', ['password_reset[password][first]' => 'a whole new one', 'password_reset[password][second]' => 'a whole new one']);
        static::assertResponseRedirects('/main/login');
        DB::clear();
        $user = DB::findOneBy(LocalUser::class, ['nickname' => 'local_user_test_user']);
        static::assertTrue($user->checkPassword('a whole new one'));
        static::assertTrue($user->getIsEmailVerified());

        // Only valid once
        $client->request('GET', $matches[1]);
        $client->followRedirect();
        static::assertResponseStatusCodeSame(400);
    }

    public function testConfirmEmail()
    {
        $client = static::createClient();
        $client->disableReboot();
        Common::setConfig('site', 'use_email', true, transient: true);
        $client->request('GET', '/main/register');
        $client->submitForm('Register', [
            'register[nickname]'         => 'confirming_user',
            'register[email]'            => 'confirming_user@provider.any',
            'register[password][first]'  => 'some password',
            'register[password][second]' => 'some password',
        ]);
        static::assertResponseRedirects();
        static::assertSame(1, preg_match('#https?://\S+#', self::lastEmail($client), $matches));
        static::assertFalse(DB::findOneBy(LocalUser::class, ['nickname' => 'confirming_user'])->getIsEmailVerified());

        $client->request('GET', str_replace('signature=', 'signature=0', $matches[0]));
        static::assertResponseStatusCodeSame(400);
        $client->request('GET', $matches[0]);
        static::assertResponseIsSuccessful();
        DB::clear();
        static::assertTrue(DB::findOneBy(LocalUser::class, ['nickname' => 'confirming_user'])->getIsEmailVerified());
    }
}
