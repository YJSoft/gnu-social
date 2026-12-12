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

    private function login(string $nickname, string $password, array $extra = [])
    {
        // This calls static::bootKernel(), and creates a "client" that is acting as the browser
        $client  = static::createClient();
        $crawler = $client->request('GET', '/main/login');
        $this->assertResponseIsSuccessful();
        $crawler = $client->submitForm('Login', [
            '_username' => $nickname,
            '_password' => $password,
            ...$extra,
        ]);
        $this->assertResponseStatusCodeSame(302);
        $crawler = $client->followRedirect();
        return [$client, $crawler];
    }

    public function testLoginSuccess()
    {
        [$client, $crawler] = self::login($nickname = 'taken_user', 'foobar');
        $this->assertRouteSame('root');
        $client->request('GET', '/feed/home');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.alert');
        $this->assertSelectorTextContains('.account', $nickname);
    }

    public function testLoginAttemptAlreadyLoggedIn()
    {
        [$client] = self::login('taken_user', 'foobar'); // Normal login
        $client->request('GET', '/main/login'); // attempt to login again
        $this->assertResponseRedirects('/');
    }

    public function testRememberMe()
    {
        foreach ([false, true] as $remember) {
            [$client] = self::login('taken_user', 'foobar', $remember ? ['_remember_me' => 'on'] : []);
            $cookies  = $client->getCookieJar();
            static::assertSame($remember, !\is_null($cookies->get('REMEMBERME')));
            // The session ends when closing the browser
            $cookies->expire('MOCKSESSID');
            $client->request('GET', '/feed/home');
            $this->assertResponseStatusCodeSame($remember ? 200 : 302);
            static::ensureKernelShutdown();
        }
    }

    public function testLoginFailure()
    {
        self::login('taken_user', 'wrong password');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert', 'Invalid credentials');
        $this->assertRouteSame('security_login');
    }

    public function testLoginEmail()
    {
        [$client, $crawler] = self::login('taken_user@provider.any', 'foobar');
        $this->assertRouteSame('root');
        $client->request('GET', '/feed/home');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.alert');
        $this->assertSelectorTextContains('.account', 'taken_user');
    }

    // --------- Register --------------

    private function register(string $nickname, string $email, string $password)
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
        [$client] = self::register('new_nickname', 'new_email@provider.any', 'foobar');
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

    private function passwordLength(string $password, string $error)
    {
        [$client] = self::register('new_nickname', 'email@provider.any', $password);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.form-error', $error);
        $this->assertRouteSame('security_register');
    }

    public function testRegisterPasswordEmpty()
    {
        self::passwordLength('', error: 'Please enter a password');
    }

    public function testRegisterPasswordShort()
    {
        self::passwordLength('f', error: 'Your password should be at least');
    }

    public function testRegisterPasswordLong()
    {
        self::passwordLength(str_repeat('f', 128), error: 'Your password should be at most');
    }

    public function testRegisterNoEmail()
    {
        [$client] = self::register('new_nickname', '', 'foobar');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.form-error', 'Please enter an email');
        $this->assertRouteSame('security_register');
    }

    private function nicknameLength(string $nickname, string $error)
    {
        [$client] = self::register($nickname, 'email@provider.any', 'foobar');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.form-error', $error);
        $this->assertRouteSame('security_register');
    }

    public function testRegisterNicknameEmpty()
    {
        self::nicknameLength('', error: 'Please enter a username');
    }

    public function testRegisterNicknameLong()
    {
        self::nicknameLength(str_repeat('f', 128), error: 'Your username must be at most');
    }

    public function testRegisterExistingNickname()
    {
        [$client] = self::register('taken_user', 'new_new_email@provider.any', 'foobar');
        $this->assertSelectorTextContains('.form-error', 'Username is already in use');
    }

    public function testRegisterExistingEmail()
    {
        [$client] = self::register('other_new_nickname', 'taken_user@provider.any', 'foobar');
        $this->assertSelectorTextContains('.form-error', 'Email is already in use');
    }

    public function testRegisterInvalidEmail()
    {
        [$client] = self::register('nicknameec1038', 'userec1038', 'foobar');
        $this->assertSelectorTextContains('.form-error', 'Invalid email');
        static::assertSame('nicknameec1038', $client->getCrawler()->filter('[name="register[nickname]"]')->attr('value'));
    }
}
