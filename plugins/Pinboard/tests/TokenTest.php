<?php

declare(strict_types = 1);

namespace Plugin\Pinboard\tests;

use App\Core\Cache;
use App\Core\DB;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Plugin\Pinboard\Entity\Token;

class TokenTest extends GNUsocialTestCase
{
    public function testGet()
    {
        static::bootKernel();
        $user  = DB::findOneBy(LocalUser::class, ['nickname' => 'taken_user']);
        $id    = $user->getId();
        $valid = Token::generateTokenString();
        Cache::delete(Token::cacheKeys($id)['user-token']);
        DB::persist($token = Token::create(['actor_id' => $id, 'token' => $valid, 'enabled' => true]));
        DB::flush();

        static::assertNull(Token::get($id, 'wrong'));
        static::assertSame($id, Token::get($id, $valid)->getUser()->getId());
        static::assertNull(Token::get($id, 'wrong')); // Also after the right one was cached
        static::assertNull(Token::get($id, null));
        static::assertNull(Token::get(null, $valid));
        static::assertSame($valid, Token::get(null, null, $user)->getToken());

        $token = Token::get(null, null, $user);
        $token->setEnabled(false);
        Cache::set(Token::cacheKeys($id)['user-token'], $token);
        static::assertNull(Token::get($id, $valid));
        Cache::delete(Token::cacheKeys($id)['user-token']);
    }
}
