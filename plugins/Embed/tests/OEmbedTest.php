<?php

declare(strict_types = 1);

namespace Plugin\Embed\tests;

use App\Core\DB;
use App\Core\VisibilityScope;
use App\Entity\Actor;
use App\Entity\Note;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;

class OEmbedTest extends GNUsocialTestCase
{
    public function testOEmbed()
    {
        $client = static::createClient();
        $author = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $public = Posting::storeLocalNote($author, 'public <note> & more', 'text/plain', locale: 'en')[1]->getUuid();
        $secret = Posting::storeLocalNote($author, 'a secret', 'text/plain', locale: 'en', scope: VisibilityScope::ADDRESSEE)[1]->getUuid();

        $client->request('GET', "/object/note/{$public}");
        static::assertResponseIsSuccessful();
        $href = $client->getCrawler()->filter('link[type="application/json+oembed"]')->attr('href');
        $client->request('GET', $href);
        static::assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        static::assertSame(['1.0', 'rich', 500], [$data['version'], $data['type'], $data['width']]);
        static::assertStringContainsString('public &lt;note&gt; &amp; more', $data['html']);
        static::assertStringStartsWith('http', $data['provider_url']);

        $client->request('GET', '/main/oembed?format=xml&maxwidth=300&url=' . urlencode("http://localhost/object/note/{$public}"));
        static::assertResponseIsSuccessful();
        $xml = simplexml_load_string($client->getResponse()->getContent());
        static::assertSame('300', (string) $xml->width);
        static::assertStringContainsString('public &lt;note&gt;', (string) $xml->html);

        foreach ([
            "http://localhost/object/note/{$secret}"   => 401,
            'http://localhost/object/note/9999999'     => 404,
            'http://localhost/feed/public'             => 404,
            "http://example.org/object/note/{$public}" => 404,
            'http://localhost/nothing/here'            => 404,
            ''                                         => 400,
        ] as $url => $status) {
            $client->request('GET', '/main/oembed?url=' . urlencode($url));
            static::assertResponseStatusCodeSame($status, $url);
        }
        $client->request('GET', '/main/oembed?format=yaml&url=' . urlencode("http://localhost/object/note/{$public}"));
        static::assertResponseStatusCodeSame(501);
    }

    public function testAttachment()
    {
        $client = static::createClient();
        $link   = DB::dql("select l from attachment_to_note l join attachment a with a.id = l.attachment_id where a.filename is not null and a.mimetype like 'image/%'")[0];
        $uuid   = Note::uuidFromId($link->getNoteId());
        $client->request('GET', '/main/oembed?maxwidth=50&url=' . urlencode("http://localhost/object/note/{$uuid}/attachment/{$link->getAttachmentId()}"));
        static::assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        static::assertSame('photo', $data['type']);
        static::assertLessThanOrEqual(50, $data['width']);
        static::assertStringEndsWith('/view', $data['url']);
    }
}
