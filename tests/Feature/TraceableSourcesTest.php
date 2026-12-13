<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Owner instruction of 2026-12-13: a source readers see as "not linked" (a movement's own statement, or a page on a
 * website a movement runs; MV-10: never linked, never its address) carries enough for a reader to trace it: who published
 * it and where, its title and date, why it is not linked, and a checked public copy on another website when there is one.
 */
class TraceableSourcesTest extends TestCase
{
    use RefreshDatabase;

    private function story(): Article
    {
        return $this->published($this->staff(), $this->category('autonomist-movements'), ['slug' => 'ipob-statement-story', 'title' => 'IPOB says members were arrested']);
    }

    public function test_an_unlinked_source_shows_who_where_when_what_and_why_but_never_its_address(): void
    {
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Statement on the Enugu arrests', 'url' => 'https://www.ipob.org/statements/enugu', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'published_on' => '2026-12-11', 'position' => 1]);
        $article->sourceRecords()->create(['title' => 'Bulletin of 11 December', 'url' => 'https://radiobiafra.co/bulletin', 'publisher' => 'Radio Biafra',
            'source_type' => 'media', 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'IPOB statement reprinted', 'url' => 'https://www.vanguardngr.com/ipob-statement', 'publisher' => 'IPOB',
            'outlet' => 'Vanguard', 'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 3]);

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Statement by IPOB on its own website, published 11 Dec 2026: “Statement on the Enugu arrests” (not linked)', false)
            ->assertSee('Radio Biafra (Media report), on a website run by a movement: “Bulletin of 11 December” (not linked)', false)
            ->assertSee('Statement by IPOB, as carried by Vanguard: “IPOB statement reprinted” (not linked)', false)
            ->assertSee('Why it is not linked: we do not link to the websites or statements of separatist and autonomist movements.')
            ->getContent();
        foreach (['ipob.org', 'radiobiafra.co', 'vanguardngr.com/ipob-statement', 'Public copy'] as $needle) {
            $this->assertStringNotContainsString($needle, $page);
        }
    }

    public function test_a_public_copy_is_linked_only_when_it_is_on_an_acceptable_other_website(): void
    {
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Statement on the Enugu arrests', 'url' => 'https://www.ipob.org/statements/enugu', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'public_url' => 'https://www.ohchr.org/en/statements/2026/12/enugu', 'position' => 1]);
        // Stored some other way, these are never linked: a movement website, the statement's own website, plain http.
        $article->sourceRecords()->create(['title' => 'Second statement', 'url' => 'https://www.ipob.org/s/2', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'public_url' => 'https://radiobiafra.co/copy', 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Third statement', 'url' => 'https://www.ipob.org/s/3', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'public_url' => 'https://news.ipob.org/copy', 'position' => 3]);
        $article->sourceRecords()->create(['title' => 'Fourth statement', 'url' => 'https://www.ipob.org/s/4', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'public_url' => 'http://www.ohchr.org/x', 'position' => 4]);

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Public copy: <a href="https://www.ohchr.org/en/statements/2026/12/enugu" rel="noopener">ohchr.org</a>', false)
            ->getContent();
        $this->assertSame(1, substr_count($page, 'Public copy:'));
        foreach (['radiobiafra', 'ipob.org', 'http://www.ohchr.org'] as $needle) {
            $this->assertStringNotContainsString($needle, $page);
        }
    }

    public function test_staff_can_add_the_carrying_outlet_date_and_a_public_copy_but_never_a_movement_website(): void
    {
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        $base = ['title' => 'IPOB statement', 'url' => 'https://www.ipob.org/statements/x', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'];

        foreach ([
            'https://radiobiafra.co/copy' => 'the website radiobiafra.co is run by a separatist or autonomist movement and is never linked',
            'https://www.ipob.org/other' => 'the website ipob.org is run by a separatist or autonomist movement and is never linked',
            'http://www.ohchr.org/x' => 'only https addresses are accepted',
        ] as $copy => $why) {
            $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $base + ['public_url' => $copy])
                ->assertSessionHasErrors(['public_url' => 'This public copy cannot be linked: '.$why.'.']);
        }
        $this->assertSame(0, $article->sourceRecords()->count());

        $this->signIn($owner)->post(route('admin.sources.store', $article), $base + ['public_url' => 'https://www.premiumtimesng.com/ipob-statement-text', 'published_on' => '2026-12-10'])
            ->assertSessionHasNoErrors();
        $record = $article->sourceRecords()->firstOrFail();
        $this->assertSame('https://www.premiumtimesng.com/ipob-statement-text', $record->public_url);
        $this->assertSame('2026-12-10', $record->published_on->toDateString());
        $this->get($article->url())->assertOk()
            ->assertSee('Statement by IPOB on its own website, published 10 Dec 2026', false)
            ->assertSee('Public copy: <a href="https://www.premiumtimesng.com/ipob-statement-text" rel="noopener">premiumtimesng.com</a>', false);
    }

    public function test_the_public_copy_and_carrying_outlet_are_part_of_what_an_approval_covers(): void
    {
        $article = $this->story();
        $source = $article->sourceRecords()->create(['title' => 'Statement', 'url' => 'https://www.ipob.org/s', 'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'position' => 1]);
        $before = $article->currentContentHash();
        $source->update(['public_url' => 'https://www.ohchr.org/x']);
        $this->assertNotSame($before, $after = $article->currentContentHash());
        $source->update(['outlet' => 'Vanguard']);
        $this->assertNotSame($after, $article->currentContentHash());
        $source->update(['public_url' => null, 'outlet' => null]);
        $this->assertSame($before, $article->currentContentHash(), 'without them, the hash is the one it had before these fields existed');
    }

    public function test_a_public_copy_never_leads_to_a_movement_by_look_alike_names_shorteners_carried_addresses_or_siblings(): void
    {
        $refused = [
            'https://ｉｐｏｂ.org/statement' => 'the website name must be written in plain letters',
            'https://xn--ipb-wka.org/statement' => 'the website name must be written in plain letters',
            'https://ow.ly/abc123' => 'the website ow.ly is a link shortener or redirector',
            'https://bit.ly/abc123' => 'the website bit.ly is a link shortener or redirector',
            'https://news.lnkd.in/x' => 'the website lnkd.in is a link shortener or redirector',
            'https://www.ohchr.org/x?ref=ipob.org' => 'the address names the website ipob.org',
            'https://www.ohchr.org/x?ref=news%2Eipob%252Eorg' => 'the address names the website ipob.org',
            'https://www.ohchr.org/go/radiobiafra.co/page' => 'the address names the website radiobiafra.co',
        ];
        foreach ($refused as $copy => $why) {
            $this->assertStringStartsWith($why, (string) \App\Services\Newsroom\PublicCopy::problem($copy, 'https://www.ipob.org/s'), $copy);
        }
        $this->assertNull(\App\Services\Newsroom\PublicCopy::problem('https://www.ohchr.org/en/statements/2026/12/enugu', 'https://www.ipob.org/s'));

        // The page uses the rule isShownUnlinked() uses: a story's source marked as on a movement's site (as the newsroom
        // marks a page whose outlet names a movement) makes its website the movement's, so a public copy there is never linked.
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/bulletin', 'publisher' => 'Radio Biafra', 'source_type' => 'media',
            'on_movement_site' => true, 'position' => 1]);
        $article->sourceRecords()->create(['title' => 'Statement', 'url' => 'https://www.ipob.org/s', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => true, 'public_url' => 'https://biafra-voice.net/copy', 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Statement two', 'url' => 'https://www.ipob.org/s2', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => true, 'public_url' => 'https://ｉｐｏｂ.org/copy', 'position' => 3]);
        $page = $this->get($article->url())->assertOk()->assertDontSee('Public copy')->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);

        // The editor's form refuses the same copy, and a shortener.
        $owner = $this->staff(Role::Owner);
        $base = ['title' => 'IPOB statement', 'url' => 'https://www.ipob.org/statements/y', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'];
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $base + ['public_url' => 'https://biafra-voice.net/copy'])
            ->assertSessionHasErrors(['public_url' => 'This public copy cannot be linked: the website biafra-voice.net is run by a separatist or autonomist movement and is never linked.']);
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $base + ['public_url' => 'https://rb.gy/x1'])
            ->assertSessionHasErrors('public_url');
        $this->assertSame(3, $article->sourceRecords()->count());
    }

    public function test_the_carried_by_name_gets_the_newsroom_text_checks(): void
    {
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        $base = ['title' => 'IPOB statement reprinted', 'url' => 'https://www.vanguardngr.com/ipob', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'];
        foreach ([
            '<b>Vanguard</b>' => 'it contains HTML markup',
            'Vanguard www.vanguardngr.com' => 'it contains a web address',
            'Vanguard via ipob.org' => 'it names the address of a movement\'s website (ipob.org)',
            'The Vanguard newspaper of Lagos and the wider south west of Nigeria' => 'it is longer than 10 words',
            'IPOB' => 'it names a movement; leave it empty when the statement is on the movement\'s own website',
        ] as $outlet => $why) {
            $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $base + ['outlet' => $outlet])
                ->assertSessionHasErrors(['outlet' => '"Carried by" is shown to readers as plain text, but '.$why.'.']);
        }
        $this->assertSame(0, $article->sourceRecords()->count());
        $this->signIn($owner)->post(route('admin.sources.store', $article), $base + ['outlet' => 'Vanguard'])->assertSessionHasNoErrors();
        $this->get($article->url())->assertOk()->assertSee('Statement by IPOB, as carried by Vanguard: “IPOB statement reprinted” (not linked)', false);
    }

    public function test_every_source_on_a_website_the_story_shows_to_be_a_movements_is_unlinked_whatever_its_publisher(): void
    {
        // Review of b03a881: a page marked as on a movement's site (the newsroom marks one whose outlet names a movement)
        // makes its website the movement's; another page of that website with a neutral publisher is unlinked too, by the
        // same rule the public copy checks use.
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/bulletin', 'publisher' => 'Radio Biafra', 'source_type' => 'media',
            'on_movement_site' => true, 'position' => 1]);
        $article->sourceRecords()->create(['title' => 'Other page', 'url' => 'https://biafra-voice.net/other', 'publisher' => 'Blog', 'source_type' => 'media', 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Army statement', 'url' => 'https://www.premiumtimesng.com/army', 'publisher' => 'Premium Times', 'source_type' => 'media', 'position' => 3]);

        $sources = $article->sourceRecords()->get();
        $this->assertSame(['biafra-voice.net'], \App\Models\ArticleSource::movementDomainsIn($sources));
        $this->assertTrue($sources[1]->isShownUnlinked($sources));
        $this->assertFalse($sources[2]->isShownUnlinked($sources));

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Blog (Media report), on a website run by a movement: “Other page” (not linked)', false)
            ->assertSee('<a href="https://www.premiumtimesng.com/army" rel="noopener">Army statement</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);
    }

    public function test_a_public_copy_host_that_merely_contains_a_movement_domain_is_judged_by_its_own_domain(): void
    {
        // cabinda.org.ao is not cabinda.org: the host is checked by domain, and only the rest of the address is scanned.
        config(['autonomist_movements.movement_domains' => [...(array) config('autonomist_movements.movement_domains'), 'cabinda.org']]);
        $this->assertNull(\App\Services\Newsroom\PublicCopy::problem('https://www.cabinda.org.ao/x', 'https://www.ipob.org/s'));
        $this->assertNotNull(\App\Services\Newsroom\PublicCopy::problem('https://news.cabinda.org/x', 'https://www.ipob.org/s'));
        $this->assertNotNull(\App\Services\Newsroom\PublicCopy::problem('https://www.ohchr.org/x#cabinda.org', 'https://www.ipob.org/s'));
        // A movement's address written as subdomains of another website is refused.
        $this->assertStringStartsWith('the address names the website ipob.org',
            (string) \App\Services\Newsroom\PublicCopy::problem('https://ipob.org.example-mirror.com/x', 'https://www.ipob.org/s'));
        $this->assertStringStartsWith('the address names the website ipob.org',
            (string) \App\Services\Newsroom\PublicCopy::problem('https://news.ipob.org.mirror-site.net/x', 'https://www.ipob.org/s'));
    }

    public function test_a_name_typed_by_staff_never_makes_an_outlet_or_a_shared_platform_the_movements(): void
    {
        // Review of d2cb901: an interview of a movement's leader on the BBC, with the person as "Publisher or originator".
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Kanu interview', 'url' => 'https://www.bbc.com/pidgin/kanu', 'publisher' => 'Nnamdi Kanu', 'source_type' => 'interview', 'position' => 1]);
        $article->sourceRecords()->create(['title' => 'Army report', 'url' => 'https://www.bbc.com/news/army', 'publisher' => 'BBC', 'source_type' => 'media', 'position' => 2]);
        // A movement's statement marked as on its site, on a shared platform: that never makes the platform the movement's.
        $article->sourceRecords()->create(['title' => 'Video statement', 'url' => 'https://www.youtube.com/watch?v=abc', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => true, 'position' => 3]);
        $article->sourceRecords()->create(['title' => 'Army video', 'url' => 'https://www.youtube.com/watch?v=def', 'publisher' => 'Nigerian Army', 'source_type' => 'media', 'position' => 4]);

        $sources = $article->sourceRecords()->get();
        $this->assertSame([], \App\Models\ArticleSource::movementDomainsIn($sources));
        $this->assertFalse($sources[1]->isShownUnlinked($sources));
        $this->assertFalse($sources[3]->isShownUnlinked($sources));

        $page = $this->get($article->url())->assertOk()
            ->assertSee('<a href="https://www.bbc.com/news/army" rel="noopener">Army report</a>', false)
            ->assertSee('<a href="https://www.youtube.com/watch?v=def" rel="noopener">Army video</a>', false)
            // The interview stays unlinked (its originator names a movement), but nothing says the BBC is a movement's website.
            ->assertSee('Nnamdi Kanu (Interview): “Kanu interview” (not linked)', false)
            ->getContent();
        $this->assertStringNotContainsString('on a website run by a movement', $page);
        $this->assertStringNotContainsString('watch?v=abc', $page);
    }
}
