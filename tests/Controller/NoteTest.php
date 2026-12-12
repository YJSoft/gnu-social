<?php

declare(strict_types = 1);

namespace App\Test\Controller;

use App\Core\DB;
use App\Core\Router;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Entity\Note;
use App\Util\GNUsocialTestCase;
use Component\Notification\Entity\Attention;
use Component\Notification\Entity\Notification;
use Component\Posting\Posting;
use Plugin\ActivityPub\Util\Model;

class NoteTest extends GNUsocialTestCase
{
    public function testIdentifiers()
    {
        $client = static::createClient();
        $client->disableReboot(); // It would lose what was stored
        $author = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $note   = Posting::storeLocalNote($author, 'a note', 'text/plain', locale: 'en')[1];
        $id     = $note->getId();
        $uuid   = $note->getUuid();
        $url    = $note->getUrl();
        static::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
        static::assertStringEndsWith("/object/note/{$uuid}", $url);

        $get = function (string $public_id, int $status) use ($client) {
            $client->request('GET', "/object/note/{$public_id}");
            static::assertResponseStatusCodeSame($status, $public_id);
        };
        $get($uuid, 200);
        static::assertStringNotContainsString("anchor-{$id}\"", $client->getResponse()->getContent());
        $get((string) $id, 404);
        $get('00000000-0000-4000-8000-000000000000', 404);

        // One from before there were UUIDs, so it's known by its number
        $legacy = Posting::storeLocalNote($author, 'an old note', 'text/plain', locale: 'en')[1];
        $number = $legacy->getId();
        DB::persist(DB::findOneBy(Note::class, ['id' => $number])->setUrl("https://localhost/object/note/{$number}"));
        DB::flush();
        $get((string) $number, 200);
        $get($legacy->getUuid(), 200);

        // Deleted ones are still known to have existed
        $delete = [];
        foreach ([$id, $number] as $n) {
            $delete[] = DB::findOneBy(Note::class, ['id' => $n])->delete($author);
            DB::flush();
        }
        $get($uuid, 410);
        $get((string) $id, 404);
        $get((string) $number, 410);
        static::assertSame($url, Model::toType($delete[0])->get('object')->get('id'));
        static::assertSame("https://localhost/object/note/{$number}", Model::toType($delete[1])->get('object')->get('id'));
    }

    public function testActivitiesAndConversations()
    {
        $client = static::createClient();
        $client->disableReboot();
        $author            = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        [$activity, $note] = Posting::storeLocalNote($author, 'in a conversation', 'text/plain', locale: 'en');
        $get               = function (string $path, int $status) use ($client) {
            $client->request('GET', $path);
            static::assertResponseStatusCodeSame($status, $path);
        };
        $get("/activity/{$activity->getUuid()}", 200);
        $get("/activity/{$activity->getId()}", 404);
        static::assertStringEndsWith("/activity/{$activity->getUuid()}", Model::toType($activity)->get('id'));

        $get($note->getConversationUrl(Router::ABSOLUTE_PATH), 200);
        static::assertSelectorTextContains('.notes', 'in a conversation');
        $get("/conversation/{$note->getConversationId()}", 404);
        $get('/conversation/00000000-0000-4000-8000-000000000000', 404);

        // From before there were UUIDs, and may still be undone
        DB::persist($activity->setUuid(null));
        DB::flush();
        $get("/activity/{$activity->getId()}", 200);
        static::assertStringEndsWith("/activity/{$activity->getId()}", Model::toType($activity)->get('id'));
    }

    public function testReplyMentions()
    {
        $client = static::createClient();
        $client->disableReboot(); // It would lose what was stored
        $make   = fn (string $nickname) => DB::findOneBy(Actor::class, ['nickname' => $nickname, 'is_local' => true]);
        $author = $make('some_user');
        $writer = $make('taken_user');
        $remote = DB::findBy(Actor::class, ['is_local' => false, 'type' => Actor::PERSON], limit: 1)[0];
        $host   = parse_url($remote->getUri(), \PHP_URL_HOST);

        $note = Posting::storeLocalNote($author, 'hello @taken_user', 'text/plain', locale: 'en')[1];
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'taken_user']));
        $open = function (Note $note) use ($client): string {
            $client->request('GET', "/conversation/reply?reply_to_id={$note->getUuid()}");
            static::assertResponseIsSuccessful();
            return $client->getCrawler()->filter('textarea[name="post_note[content]"]')->text(normalizeWhitespace: false);
        };
        static::assertSame('@some_user ', $open($note)); // Not who is replying

        $client->submitForm('Post', ['post_note[content]' => '@some_user a reply', 'post_note[_next]' => "/conversation/reply?reply_to_id={$note->getUuid()}"]);
        $reply = DB::findOneBy(Note::class, ['content' => '@some_user a reply']);
        static::assertSame([$note->getId(), $note->getConversationId()], [$reply->getReplyTo(), $reply->getConversationId()]);
        static::assertSame([$author->getId()], $reply->getAttentionTargetIds());
        static::assertSame(1, DB::dql('select count(n) c from ' . Notification::class . ' n join activity a with a.id = n.activity_id where a.object_type = \'note\' and a.object_id = :id and n.target_id = :target', ['id' => $reply->getId(), 'target' => $author->getId()])[0]['c']);

        // From another server, and it mentioned someone else
        $from_remote = Note::create(['actor_id' => $remote->getId(), 'content' => '<p>@<span>someone</span></p>', 'content_type' => 'text/html', 'is_local' => false, 'scope' => VisibilityScope::EVERYWHERE, 'conversation_id' => $note->getConversationId()]);
        DB::persist($from_remote);
        foreach ([$author, $writer] as $target) {
            DB::persist(Attention::create(['object_type' => Note::schemaName(), 'object_id' => $from_remote->getId(), 'target_id' => $target->getId()]));
        }
        DB::flush();
        static::assertSame("@{$remote->getNickname()}@{$host} @some_user ", $open($from_remote));
    }
}
