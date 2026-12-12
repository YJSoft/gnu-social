<?php

declare(strict_types = 1);

namespace Plugin\Poll\tests;

use App\Core\DB;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\GNUsocialTestCase;
use Plugin\Poll\Entity\Poll;
use Plugin\Poll\Entity\PollResponse;

class PollTest extends GNUsocialTestCase
{
    public function testCreateAndVote()
    {
        $client = static::createClient();
        $user   = DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']);
        $client->loginUser($user);

        $client->request('GET', '/main/poll/new');
        static::assertResponseIsSuccessful();
        $client->submitForm('Post', ['post_poll[question]' => 'same options?', 'post_poll[option_1]' => 'yes', 'post_poll[option_2]' => ' yes ']);
        static::assertSelectorTextContains('.form-error', 'A poll needs at least two different options');
        static::assertNull(DB::findOneBy(Poll::class, ['question' => 'same options?'], return_null: true));

        $client->request('GET', '/main/poll/new');
        $client->submitForm('Post', ['post_poll[question]' => 'which one?', 'post_poll[option_1]' => 'this', 'post_poll[option_2]' => 'that']);
        $poll = DB::findOneBy(Poll::class, ['question' => 'which one?']);
        $uuid = Note::uuidFromId($poll->getNoteId());
        static::assertResponseRedirects("/object/note/{$uuid}");
        static::assertSame(['this', 'that'], $poll->getOptionsArr());

        $client->followRedirect();
        $name = "poll_vote_{$poll->getUuid()}";
        // Each form can only be submitted once
        $other_tab = $client->getCrawler()->selectButton('Vote')->form();
        $client->request('GET', "/object/note/{$uuid}");
        $client->submitForm('Vote'); // Without choosing anything
        static::assertResponseStatusCodeSame(400);
        $form = $client->request('GET', "/object/note/{$uuid}")->selectButton('Vote')->form();
        $client->submit($form, ["{$name}[selection]" => '2']);
        static::assertResponseRedirects("/object/note/{$uuid}");
        static::assertTrue(PollResponse::exists($poll->getId(), $user->getId()));
        $client->followRedirect();
        static::assertSelectorNotExists('.poll form');
        static::assertSelectorTextContains('.poll-results li:nth-child(2)', '100% (1)');

        // Only once
        $client->submit($other_tab, ["{$name}[selection]" => '1']);
        static::assertResponseStatusCodeSame(400);
        static::assertSame(1, DB::count(PollResponse::class, ['poll_id' => $poll->getId()]));
    }
}
