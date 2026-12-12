<?php

declare(strict_types = 1);

// {{{ License

// This file is part of GNU social - https://www.gnu.org/software/social
//
// GNU social is free software: you can redistribute it and/or modify
// it under the terms of the GNU Affero General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// GNU social is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU Affero General Public License for more details.
//
// You should have received a copy of the GNU Affero General Public License
// along with GNU social.  If not, see <http://www.gnu.org/licenses/>.

// }}}

namespace App\Test\Controller;

use App\Util\GNUsocialTestCase;

class SecurityTest extends GNUsocialTestCase
{
    // --------- Login --------------

    private function testLogin(string $nickname, string $password)
    {
        // This calls static::bootKernel(), and creates a "client" that is acting as the browser
        $client  = static::createClient();
        $crawler = $client->request('GET', '/main/login');
        $this->assertResponseIsSuccessful();
        // $form = $crawler->selectButton('Sign in')->form();
        $crawler = $client->submitForm('Sign in', [
            '_username' => $nickname,
            '_password' => $password,
        ]);
        $this->assertResponseStatusCodeSame(302);
        $crawler = $client->followRedirect();
        return [$client, $crawler];
    }

    public function testLoginSuccess()
    {
        [$client, $crawler] = self::testLogin($nickname = 'taken_user', 'foobar');
        $this->assertRouteSame('root');
        $client->followRedirect();
        $this->assertSelectorNotExists('.alert');
        $this->assertSelectorTextContains('.profile-info-url-nickname', $nickname);
    }

    public function testLoginAttemptAlreadyLoggedIn()
    {
        [$client] = self::testLogin('taken_user', 'foobar'); // Normal login
        $crawler  = $client->request('GET', '/main/login'); // attempt to login again
        $client->followRedirect();
        $this->assertRouteSame('root');
    }

    public function testLoginFailure()
    {
        self::testLogin('taken_user', 'wrong password');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert', 'The presented password is invalid.');
        $this->assertRouteSame('security_login');
    }

    public function testLoginEmail()
    {
        [$client, $crawler] = self::testLogin('taken_user@provider.any', 'foobar');
        $this->assertRouteSame('root');
        $client->followRedirect();
        $this->assertSelectorNotExists('.alert');
        $this->assertSelectorTextContains('.profile-info-url-nickname', 'taken_user');
    }

    // --------- Register --------------

    private function testRegister(string $nickname, string $email, string $password)
    {
        $client  = static::createClient();
        $crawler = $client->request('GET', '/main/register');
        $this->assertResponseIsSuccessful();
        $crawler = $client->submitForm('Register', [
            'register[nickname]'         => $nickname,
            'register[email]'            => $email,
            'register[password][first]'  => $password,
            'register[password][second]' => $password,
        ]);
        return [$client, $crawler];
    }

    public function testRegisterSuccess()
    {
        [$client] = self::testRegister('new_nickname', 'new_email@provider.any', 'foobar');
        $this->assertResponseStatusCodeSame(302);
        $crawler = $client->followRedirect();
        $this->assertRouteSame('security_login');
        $this->assertSelectorNotExists('.alert');
    }

    public function testRegisterDifferentPassword()
    {
        $client  = static::createClient();
        $crawler = $client->request('GET', '/main/register');
        $this->assertResponseIsSuccessful();
        $crawler = $client->submitForm('Register', [
            'register[nickname]'         => 'new_user',
            'register[email]'            => 'new_email@provider.any',
            'register[password][first]'  => 'fooobar',
            'register[password][second]' => 'barquux',
        ]);
        $this->assertSelectorTextContains('form[name=register] ul li', 'The password fields must match');
        $this->assertResponseStatusCodeSame(200);
        $this->assertRouteSame('security_register');
    }

    private function testRegisterPasswordLength(string $password, string $error)
    {
        [$client] = self::testRegister('new_nickname', 'email@provider.any', $password);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.form-error', $error);
        $this->assertRouteSame('security_register');
    }

    public function testRegisterPasswordEmpty()
    {
        self::testRegisterPasswordLength('', error: 'Please enter a password');
    }

    public function testRegisterPasswordShort()
    {
        self::testRegisterPasswordLength('f', error: 'Your password should be at least');
    }

    public function testRegisterPasswordLong()
    {
        self::testRegisterPasswordLength(str_repeat('f', 128), error: 'Your password should be at most');
    }

    private function testRegisterNoEmail()
    {
        [$client] = self::testRegister('new_nickname', '', 'foobar');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.form-error', 'Please enter an email');
        $this->assertRouteSame('security_register');
    }

    private function testRegisterNicknameLength(string $nickname, string $error)
    {
        [$client] = self::testRegister($nickname, 'email@provider.any', 'foobar');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.form-error', $error);
        $this->assertRouteSame('security_register');
    }

    public function testRegisterNicknameEmpty()
    {
        self::testRegisterNicknameLength('', error: 'Please enter a username');
    }

    public function testRegisterNicknameLong()
    {
        self::testRegisterNicknameLength(str_repeat('f', 128), error: 'Your username must be at most');
    }

    public function testRegisterExistingNickname()
    {
        [$client] = self::testRegister('taken_user', 'new_new_email@provider.any', 'foobar');
        $this->assertSelectorTextContains('.stacktrace', 'App\Util\Exception\NicknameTakenException');
    }

    public function testRegisterExistingEmail()
    {
        [$client] = self::testRegister('other_new_nickname', 'taken_user@provider.any', 'foobar');
        $this->assertSelectorTextContains('.stacktrace', 'App\Util\Exception\EmailTakenException');
    }

    // public function testInvalidEmail()
    // {
    //     [$client] = self::testRegister('nicknameec1038', 'userec1038', 'foobar');
    //     $this->assertSelectorTextContains('.stacktrace', 'App\Util\Exception\EmailException');
    // }
}
