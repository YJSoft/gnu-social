<?php

declare(strict_types = 1);

namespace Component\Posting\tests;

use App\Core\DB;
use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\GNUsocialTestCase;
use Component\Posting\Posting;

class PostingTest extends GNUsocialTestCase
{
    public function testHTML()
    {
        static::bootKernel();
        $author                = DB::findOneBy(Actor::class, ['nickname' => 'some_user', 'is_local' => true]);
        $admin                 = DB::findOneBy(Actor::class, ['nickname' => 'admin', 'is_local' => true]);
        [, $note, $attentions] = Posting::storeLocalNote($author, '<p>hi @admin, see https://example.org/a and #atag &amp; more <a href="https://example.org/b">https://example.org/c</a></p><pre>#notag</pre><script>alert(1)</script>', 'text/html', locale: 'en');
        $rendered              = $note->getRendered();
        static::assertStringContainsString('href="https://example.org/a"', $rendered);
        static::assertStringContainsString('/note-tag/atag', $rendered);
        // The whole mention is the link, and shows the address rather than the name
        static::assertMatchesRegularExpression('%hi <span class="h-card" translate="no"><a href="https?://[^"]+" class="u-url mention" title="[^"]+">@<span>admin</span></a></span>, see%', $rendered);
        static::assertStringContainsString('&amp; more', $rendered);
        static::assertStringNotContainsString('href="https://example.org/c"', $rendered);
        static::assertStringNotContainsString('/note-tag/notag', $rendered);
        static::assertStringNotContainsString('script', $rendered);
        static::assertArrayHasKey($admin->getId(), $attentions);
    }

    public function testEmptyNote()
    {
        $client = static::createClient();
        $client->loginUser(DB::findOneBy(LocalUser::class, ['nickname' => 'some_user']));
        $client->request('GET', '/feed/public');
        $client->submitForm('Post', []);
        static::assertResponseStatusCodeSame(422);
        static::assertSelectorTextContains('.posting-form', 'You must enter content or provide at least one attachment to post a note.');
        // It can be sent again from there
        $client->submitForm('Post', ['post_note[content]' => 'now with content']);
        static::assertResponseRedirects();
        static::assertNotNull(DB::findOneBy('note', ['content' => 'now with content'], return_null: true));
    }
}
