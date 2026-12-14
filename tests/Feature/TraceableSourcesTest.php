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

        // The page uses the rule isShownUnlinked() uses: a story's source marked as on a movement's site makes its website
        // the movement's, so a public copy there is never linked. Staff add the "Radio Biafra" media report through the form
        // and answer "Yes" to "Is this website run by the movement?", with no mark set by hand.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/bulletin', 'publisher' => 'Radio Biafra',
            'source_type' => 'media', 'on_movement_site' => '1'])->assertSessionHasNoErrors();
        $article->sourceRecords()->create(['title' => 'Statement', 'url' => 'https://www.ipob.org/s', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => true, 'public_url' => 'https://biafra-voice.net/copy', 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Statement two', 'url' => 'https://www.ipob.org/s2', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => true, 'public_url' => 'https://ｉｐｏｂ.org/copy', 'position' => 3]);
        $page = $this->get($article->url())->assertOk()->assertDontSee('Public copy')->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);

        // The editor's form refuses the same copy, and a shortener.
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
        // Reviews of b03a881, 7639314 and 3dbdfbe: staff add a "Radio Biafra" media report through the form, with no mark
        // set by hand, and answer "Yes" to "Is this website run by the movement?". Its website is then the movement's:
        // another page of it with a neutral publisher is unlinked, a public copy on it is refused, and its address appears
        // nowhere on the page.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/bulletin', 'publisher' => 'Radio Biafra', 'source_type' => 'media', 'on_movement_site' => '1'],
            ['title' => 'Other page', 'url' => 'https://biafra-voice.net/other', 'publisher' => 'Blog', 'source_type' => 'media'],
            ['title' => 'Army statement', 'url' => 'https://www.premiumtimesng.com/army', 'publisher' => 'Premium Times', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources[0]->on_movement_site);
        $this->assertSame('staff', $sources[0]->movement_mark_by);
        $this->assertNull($sources[1]->on_movement_site);
        $this->assertNull($sources[2]->on_movement_site);
        $this->assertSame(['biafra-voice.net'], \App\Models\ArticleSource::movementDomainsIn($sources));
        $this->assertTrue($sources[1]->isShownUnlinked($sources));
        $this->assertFalse($sources[2]->isShownUnlinked($sources));

        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://www.ipob.org/statements/z',
            'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'public_url' => 'https://biafra-voice.net/copy'])
            ->assertSessionHasErrors(['public_url' => 'This public copy cannot be linked: the website biafra-voice.net is run by a separatist or autonomist movement and is never linked.']);
        $this->assertSame(3, $article->sourceRecords()->count());

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Radio Biafra (Media report), on a website run by a movement: “Bulletin” (not linked)', false)
            ->assertSee('Blog (Media report), on a website run by a movement: “Other page” (not linked)', false)
            ->assertSee('<a href="https://www.premiumtimesng.com/army" rel="noopener">Army statement</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);
    }

    public function test_staff_mark_a_source_as_on_a_movements_website_with_a_box_and_can_change_it_before_approval(): void
    {
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'draft-movement-story']);
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Bulletin', 'url' => 'https://ndigbo-voice.example.net/a',
            'publisher' => 'Community radio', 'source_type' => 'other', 'on_movement_site' => '1'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Other', 'url' => 'https://lagos-weekly.example.com/b',
            'publisher' => 'Lagos Weekly', 'source_type' => 'media'])->assertSessionHasNoErrors();
        [$marked, $plain] = $draft->sourceRecords()->get()->all();
        $this->assertTrue($marked->on_movement_site);
        $this->assertSame('staff', $marked->movement_mark_by);
        $this->assertNull($plain->on_movement_site);

        // The box is refused on a known independent outlet's website, so readers are never told the BBC is a movement's.
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $draft), ['title' => 'Report', 'url' => 'https://www.bbc.com/news/x',
            'publisher' => 'BBC', 'source_type' => 'media', 'on_movement_site' => '1'])
            ->assertSessionHasErrors(['on_movement_site' => 'bbc.com is a known independent news outlet, not a movement\'s own website. Answer "No"; for a movement\'s statement it carried, use "Carried by".']);
        $this->assertSame(2, $draft->sourceRecords()->count());

        // The list shows the mark, and the question is on the form.
        $this->signIn($owner)->get(route('admin.edit', $draft))->assertOk()
            ->assertSee('Is this website run by a separatist or autonomist movement?', false)
            ->assertSee('No, it is an independent or official website', false)
            ->assertSee('On a movement\'s own website: never linked (marked by staff)', false)
            ->assertSee(route('admin.sources.movement-site', $plain), false);

        // Staff set and clear it; each change is recorded.
        $this->signIn($owner)->patch(route('admin.sources.movement-site', $plain), ['on_movement_site' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($plain->fresh()->on_movement_site);
        $this->assertSame('staff', $plain->fresh()->movement_mark_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'article.source_marked_movement_site']);
        $this->signIn($owner)->patch(route('admin.sources.movement-site', $plain), ['on_movement_site' => '0'])->assertSessionHasNoErrors();
        $this->assertNull($plain->fresh()->on_movement_site);
        $this->assertDatabaseHas('audit_logs', ['event' => 'article.source_unmarked_movement_site']);

        // Someone who may not manage the story's sources cannot change it.
        $this->signIn($this->staff(Role::Analyst))->patch(route('admin.sources.movement-site', $plain), ['on_movement_site' => '1'])->assertForbidden();
        $this->assertNull($plain->fresh()->on_movement_site);

        // On a public story the mark can be added, never removed. A staff "Yes" is a statement staff made, so readers are told.
        $story = $this->story();
        $this->signIn($owner)->post(route('admin.sources.store', $story), ['title' => 'Page', 'url' => 'https://ndigbo-news.example.org/c',
            'publisher' => 'Community paper', 'source_type' => 'media'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $story), ['title' => 'Paper', 'url' => 'https://www.vanguardngr.com/d',
            'publisher' => 'Vanguard', 'source_type' => 'media'])->assertSessionHasNoErrors();
        [$source, $vanguard] = $story->sourceRecords()->get()->all();
        $this->signIn($owner)->from('/admin')->patch(route('admin.sources.movement-site', $vanguard), ['on_movement_site' => '1'])->assertSessionHasErrors('on_movement_site');
        $this->assertNull($vanguard->fresh()->on_movement_site);
        $this->signIn($owner)->patch(route('admin.sources.movement-site', $source), ['on_movement_site' => '1'])->assertSessionHasNoErrors();
        $this->signIn($owner)->from('/admin')->patch(route('admin.sources.movement-site', $source), ['on_movement_site' => '0'])
            ->assertSessionHasErrors(['on_movement_site' => 'This mark cannot be removed once the story is approved or public. Add a correction instead.']);
        $this->assertTrue($source->fresh()->on_movement_site);
        $page = $this->get($story->url())->assertOk()->assertSee('Community paper (Media report), on a website run by a movement: “Page” (not linked)', false)->getContent();
        $this->assertStringNotContainsString('ndigbo-news.example.org', $page);
    }

    public function test_a_mark_that_follows_from_the_rules_can_never_be_removed(): void
    {
        // Review of 23ca2da, blocker probe, on the newsroom path (final review of 3dbdfbe: the newsroom's outlet mark is a
        // rule mark): a draft (newsroom movement stories wait in review), a statement with a public copy on
        // biafra-voice.net, "Radio Biafra" (media) on biafra-voice.net/a as NewsroomPublisher stores it (its outlet names
        // a movement), and a sibling on biafra-voice.net/b. Unticking A must be refused, or B and the copy would become links.
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'probe-movement-story']);
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'IPOB statement', 'url' => 'https://www.ipob.org/statements/p', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'public_url' => 'https://biafra-voice.net/copy'])->assertSessionHasNoErrors();
        $a = $draft->sourceRecords()->create(['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/a', 'publisher' => 'Radio Biafra', 'source_type' => 'media',
            'on_movement_site' => true, 'movement_mark_by' => 'staff', 'position' => 2]);
        // movement_mark_by is not mass assignable: the newsroom's mark stays a rule mark.
        $this->assertNull($a->fresh()->movement_mark_by);
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Other page', 'url' => 'https://biafra-voice.net/b', 'publisher' => 'Blog',
            'source_type' => 'media'])->assertSessionHasNoErrors();
        $a = $a->fresh();
        $this->assertTrue($a->on_movement_site);
        $this->assertNull($a->movement_mark_by);
        $this->signIn($owner)->get(route('admin.edit', $draft))->assertOk()
            ->assertSee('On a movement\'s own website: never linked (by rule)', false)
            ->assertDontSee('Remove the movement-website mark');
        $this->signIn($owner)->from('/admin')->patch(route('admin.sources.movement-site', $a), ['on_movement_site' => '0'])
            ->assertSessionHasErrors(['on_movement_site' => 'This mark cannot be removed: the website is on the list of movement websites, or the mark was set by the newsroom or before staff were asked, and removing it could make a movement\'s website a link. Readers are told only that the source is not linked.']);
        $this->assertTrue($a->fresh()->on_movement_site);

        // A mark the newsroom set (its outlet named a movement; any type) is a rule mark too.
        $desk = $draft->sourceRecords()->create(['title' => 'Desk page', 'url' => 'https://biafra-radio.example.net/x', 'publisher' => 'Biafra Radio desk',
            'source_type' => 'official', 'on_movement_site' => true, 'position' => 9]);
        $this->signIn($owner)->from('/admin')->patch(route('admin.sources.movement-site', $desk), ['on_movement_site' => '0'])->assertSessionHasErrors('on_movement_site');
        $this->assertTrue($desk->fresh()->on_movement_site);

        $draft->update(['status' => 'published', 'publish_at' => now()->subMinute(), 'first_published_at' => now()->subMinute()]);
        $page = $this->get($draft->fresh()->url())->assertOk()
            // Final review of f0f844a: the newsroom's mark unlinks the website but tells readers nothing about who runs it.
            ->assertSee('Radio Biafra (Media report): “Bulletin” (not linked)', false)
            ->assertSee('Blog (Media report): “Other page” (not linked)', false)
            ->assertSee('Statement by IPOB on its own website', false)
            ->assertDontSee('Public copy')
            ->getContent();
        $this->assertStringNotContainsString('on a website run by a movement', $page);
        $this->assertSame(0, substr_count($page, 'biafra-voice.net'));
    }

    public function test_a_mark_on_a_shared_host_never_makes_it_a_movements_website(): void
    {
        // Review of 23ca2da: "Radio Biafra" on podcasts.apple.com or vimeo.com is unlinked itself (its publisher names a
        // movement; the form asks nothing on a shared host), but neither host is the movement's: the BBC's and the army's
        // pages there stay links and nothing claims a movement runs the website.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Radio Biafra podcast', 'url' => 'https://podcasts.apple.com/ng/podcast/radio-biafra/id1', 'publisher' => 'Radio Biafra', 'source_type' => 'media'],
            ['title' => 'Radio Biafra video', 'url' => 'https://vimeo.com/radiobiafra', 'publisher' => 'Radio Biafra', 'source_type' => 'media'],
            ['title' => 'BBC podcast', 'url' => 'https://podcasts.apple.com/gb/podcast/global-news/id2', 'publisher' => 'BBC', 'source_type' => 'media'],
            ['title' => 'Army video', 'url' => 'https://vimeo.com/nigerianarmy', 'publisher' => 'Nigerian Army', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        $this->assertSame([], \App\Models\ArticleSource::movementDomainsIn($sources));
        $page = $this->get($article->url())->assertOk()
            ->assertSee('<a href="https://podcasts.apple.com/gb/podcast/global-news/id2" rel="noopener">BBC podcast</a>', false)
            ->assertSee('<a href="https://vimeo.com/nigerianarmy" rel="noopener">Army video</a>', false)
            ->assertSee('Radio Biafra (Media report): “Radio Biafra podcast” (not linked)', false)
            ->getContent();
        $this->assertStringNotContainsString('on a website run by a movement', $page);
        $this->assertStringNotContainsString('radiobiafra', $page);
        $this->assertStringNotContainsString('radio-biafra/id1', $page);
    }

    public function test_a_mark_covers_its_exact_host_on_medium_and_substack(): void
    {
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Radio Biafra blog', 'url' => 'https://radiobiafra.medium.com/p1', 'publisher' => 'Radio Biafra', 'source_type' => 'media', 'on_movement_site' => '1'],
            ['title' => 'Blog two', 'url' => 'https://radiobiafra.medium.com/p2', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'Analysis', 'url' => 'https://otherwriter.medium.com/x', 'publisher' => 'Analyst', 'source_type' => 'media'],
            ['title' => 'Essay', 'url' => 'https://medium.com/@someone/y', 'publisher' => 'Essayist', 'source_type' => 'media'],
            ['title' => 'Newsletter', 'url' => 'https://biafranews.substack.com/p/one', 'publisher' => 'Radio Biafra', 'source_type' => 'media', 'on_movement_site' => '1'],
            ['title' => 'Newsletter two', 'url' => 'https://biafranews.substack.com/p/two', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'Other newsletter', 'url' => 'https://otherwriter.substack.com/p/x', 'publisher' => 'Analyst', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        $this->assertSame(['radiobiafra.medium.com', 'biafranews.substack.com'], \App\Models\ArticleSource::movementDomainsIn($sources));
        $page = $this->get($article->url())->assertOk()
            ->assertSee('Writer (Other), on a website run by a movement: “Blog two” (not linked)', false)
            ->assertSee('Writer (Other), on a website run by a movement: “Newsletter two” (not linked)', false)
            ->assertSee('<a href="https://otherwriter.medium.com/x" rel="noopener">Analysis</a>', false)
            ->assertSee('<a href="https://medium.com/@someone/y" rel="noopener">Essay</a>', false)
            ->assertSee('<a href="https://otherwriter.substack.com/p/x" rel="noopener">Other newsletter</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('radiobiafra.medium.com', $page);
        $this->assertStringNotContainsString('biafranews.substack.com', $page);
    }

    public function test_a_mark_on_a_per_subdomain_hosting_platform_makes_only_that_host_the_movements(): void
    {
        // Review of 7639314: biafranews.substack.com is one website; substack.com is not the movement's.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Newsletter', 'url' => 'https://biafranews.substack.com/p/one', 'publisher' => 'Newsletter desk', 'source_type' => 'other', 'on_movement_site' => '1'],
            ['title' => 'Site', 'url' => 'https://biafravoice.netlify.app/a', 'publisher' => 'Site desk', 'source_type' => 'other', 'on_movement_site' => '1'],
            ['title' => 'Newsletter two', 'url' => 'https://biafranews.substack.com/p/two', 'publisher' => 'Writer', 'source_type' => 'media'],
            ['title' => 'Site two', 'url' => 'https://www.biafravoice.netlify.app/b', 'publisher' => 'Writer', 'source_type' => 'media'],
            ['title' => 'Analysis', 'url' => 'https://otherwriter.substack.com/p/x', 'publisher' => 'Analyst', 'source_type' => 'media'],
            ['title' => 'Tracker', 'url' => 'https://conflict-tracker.netlify.app/y', 'publisher' => 'Researchers', 'source_type' => 'data'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        $this->assertSame(['biafranews.substack.com', 'biafravoice.netlify.app'], \App\Models\ArticleSource::movementDomainsIn($sources));
        $this->assertTrue($sources[2]->isShownUnlinked($sources));
        $this->assertTrue($sources[3]->isShownUnlinked($sources));
        $this->assertFalse($sources[4]->isShownUnlinked($sources));
        $this->assertFalse($sources[5]->isShownUnlinked($sources));
        $this->assertNull(\App\Models\ArticleSource::movementSiteOf('https://substack.com/discover'));
        $this->assertNull(\App\Models\ArticleSource::movementSiteOf('https://www.facebook.com/ipob'));

        $page = $this->get($article->url())->assertOk()
            // Staff answered "Yes" for that site, so readers are told.
            ->assertSee('Writer (Media report), on a website run by a movement: “Newsletter two” (not linked)', false)
            ->assertSee('<a href="https://otherwriter.substack.com/p/x" rel="noopener">Analysis</a>', false)
            ->assertSee('<a href="https://conflict-tracker.netlify.app/y" rel="noopener">Tracker</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('biafranews.substack.com', $page);
        $this->assertStringNotContainsString('biafravoice.netlify.app', $page);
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
        // Review of 7639314: the whole host is scanned, so a movement's address ahead of another suffix is refused too.
        foreach (['https://ipob.org.com/x', 'https://ipob.org.com.ng/x', 'https://www.ipob.org.com.ng/x'] as $copy) {
            $this->assertStringStartsWith('the address names the website ipob.org', (string) \App\Services\Newsroom\PublicCopy::problem($copy, 'https://www.ipob.org/s'), $copy);
        }
    }

    public function test_a_name_typed_by_staff_never_makes_an_outlet_or_a_shared_platform_the_movements(): void
    {
        // Review of d2cb901: an interview of a movement's leader on the BBC, with the person as "Publisher or originator".
        // Added through the editor's form: an interview is not marked by the name of the person interviewed.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Kanu interview', 'url' => 'https://www.bbc.com/pidgin/kanu', 'publisher' => 'Nnamdi Kanu', 'source_type' => 'interview'],
            ['title' => 'Army report', 'url' => 'https://www.bbc.com/news/army', 'publisher' => 'BBC', 'source_type' => 'media'],
            // A movement's statement marked as on its site, on a whole-host platform: that never makes the platform the movement's.
            ['title' => 'Video statement', 'url' => 'https://www.youtube.com/watch?v=abc', 'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'on_movement_site' => '1'],
            ['title' => 'Army video', 'url' => 'https://www.youtube.com/watch?v=def', 'publisher' => 'Nigerian Army', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }

        $sources = $article->sourceRecords()->get();
        $this->assertNull($sources[0]->on_movement_site);
        $this->assertTrue($sources[2]->on_movement_site);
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

    public function test_a_movement_name_on_an_independent_outlet_never_marks_the_outlet(): void
    {
        // Review of 8e29deb, blocker: a BBC page with "Nnamdi Kanu" as publisher is unlinked itself, but the BBC is not a
        // movement's website: no mark, no claim, and its other pages stay links. The box is refused there too.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Kanu', 'url' => 'https://www.bbc.com/pidgin/kanu', 'publisher' => 'Nnamdi Kanu', 'source_type' => 'media'],
            ['title' => 'BBC army', 'url' => 'https://www.bbc.com/news/army', 'publisher' => 'BBC', 'source_type' => 'media'],
            ['title' => 'Ekpa', 'url' => 'https://www.vanguardngr.com/ekpa', 'publisher' => 'Simon Ekpa', 'source_type' => 'other'],
            ['title' => 'Vanguard army', 'url' => 'https://www.vanguardngr.com/army', 'publisher' => 'Vanguard', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'Ekpa two', 'url' => 'https://www.vanguardngr.com/ekpa2',
            'publisher' => 'Simon Ekpa', 'source_type' => 'media', 'on_movement_site' => '1'])->assertSessionHasErrors('on_movement_site');
        $sources = $article->sourceRecords()->get();
        $this->assertCount(4, $sources);
        $this->assertNull($sources[0]->on_movement_site);
        $this->assertNull($sources[2]->on_movement_site);
        $this->assertFalse($sources[0]->markedByRule());
        $this->assertSame([], \App\Models\ArticleSource::movementDomainsIn($sources));
        $this->assertSame([], \App\Models\ArticleSource::claimHostsIn($sources));

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Nnamdi Kanu (Media report): “Kanu” (not linked)', false)
            ->assertSee('Simon Ekpa (Other): “Ekpa” (not linked)', false)
            ->assertSee('<a href="https://www.bbc.com/news/army" rel="noopener">BBC army</a>', false)
            ->assertSee('<a href="https://www.vanguardngr.com/army" rel="noopener">Vanguard army</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('on a website run by a movement', $page);
        $this->assertStringNotContainsString('pidgin/kanu', $page);
    }

    public function test_a_mark_unlinks_the_whole_website_but_claims_only_its_own_host(): void
    {
        // Review of 8e29deb: "Radio Biafra" at www.biafra-voice.net keeps news. and m.biafra-voice.net unlinked too, and
        // one at radio.biafra-free.net keeps biafra-free.net unlinked. Only the marked host itself is said to be run by
        // a movement; the other parts are unlinked without that claim.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Bulletin', 'url' => 'https://www.biafra-voice.net/a', 'publisher' => 'Radio Biafra', 'source_type' => 'media', 'on_movement_site' => '1'],
            ['title' => 'Same host', 'url' => 'https://biafra-voice.net/c', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'News part', 'url' => 'https://news.biafra-voice.net/d', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'Mobile part', 'url' => 'https://m.biafra-voice.net/e', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'Free radio', 'url' => 'https://radio.biafra-free.net/a', 'publisher' => 'Radio Biafra', 'source_type' => 'media', 'on_movement_site' => '1'],
            ['title' => 'Parent site', 'url' => 'https://biafra-free.net/b', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'Army', 'url' => 'https://www.premiumtimesng.com/army', 'publisher' => 'Premium Times', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        $this->assertSame(['biafra-voice.net', 'biafra-free.net'], \App\Models\ArticleSource::movementDomainsIn($sources));
        // The editor's public copy check agrees with the page.
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://www.ipob.org/statements/q',
            'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'public_url' => 'https://news.biafra-voice.net/copy'])->assertSessionHasErrors('public_url');

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Writer (Other), on a website run by a movement: “Same host” (not linked)', false)
            ->assertSee('Writer (Other): “News part” (not linked)', false)
            ->assertSee('Writer (Other): “Mobile part” (not linked)', false)
            ->assertSee('Writer (Other): “Parent site” (not linked)', false)
            ->assertSee('<a href="https://www.premiumtimesng.com/army" rel="noopener">Army</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);
        $this->assertStringNotContainsString('biafra-free.net', $page);
    }

    public function test_blogspot_country_addresses_are_the_same_site(): void
    {
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Radio blog', 'url' => 'https://radiobiafra.blogspot.com/2026/12/a.html', 'publisher' => 'Radio Biafra', 'source_type' => 'other', 'on_movement_site' => '1'],
            ['title' => 'Country copy', 'url' => 'https://radiobiafra.blogspot.com.ng/2026/12/b.html', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'UK copy', 'url' => 'https://radiobiafra.blogspot.co.uk/2026/12/c.html', 'publisher' => 'Writer', 'source_type' => 'other'],
            ['title' => 'Another blog', 'url' => 'https://otherwriter.blogspot.com/x.html', 'publisher' => 'Analyst', 'source_type' => 'media'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources[0]->on_movement_site);
        $this->assertFalse($sources[0]->markedByRule());
        $this->assertSame(['radiobiafra.blogspot.com'], \App\Models\ArticleSource::movementDomainsIn($sources));
        $page = $this->get($article->url())->assertOk()
            ->assertSee('Writer (Other), on a website run by a movement: “Country copy” (not linked)', false)
            ->assertSee('Writer (Other), on a website run by a movement: “UK copy” (not linked)', false)
            ->assertSee('<a href="https://otherwriter.blogspot.com/x.html" rel="noopener">Another blog</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('radiobiafra.blogspot', $page);
    }

    public function test_a_movement_name_typed_for_an_official_site_never_marks_it(): void
    {
        // Final review of 3dbdfbe, blocker: names typed in the editor are never guessed into a mark. A publisher that
        // names a movement makes the form ask; staff answer "No" for an official or UN website, which marks nothing.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        $named = [
            ['title' => 'Ministry statement', 'url' => 'https://fmino.gov.ng/ipob-statement', 'publisher' => 'IPOB statement reported by the Federal Ministry of Information', 'source_type' => 'other'],
            ['title' => 'Army statement', 'url' => 'https://army.mil.ng/esn-statement', 'publisher' => 'Nigerian Army statement on ESN', 'source_type' => 'other'],
            ['title' => 'UN experts', 'url' => 'https://www.ohchr.org/en/press-releases/ambazonia', 'publisher' => 'UN experts on Ambazonia', 'source_type' => 'other'],
        ];
        foreach ($named as $source) {
            $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $source)
                ->assertSessionHasErrors(['on_movement_site' => 'The publisher names a movement. Say whether this website is run by the movement: "Yes", or "No, it is an independent or official website". We do not guess from the name.']);
        }
        $this->assertSame(0, $article->sourceRecords()->count());
        foreach ([
            ...array_map(fn (array $source) => $source + ['on_movement_site' => '0'], $named),
            ['title' => 'Ministry record', 'url' => 'https://fmino.gov.ng/records/1', 'publisher' => 'Federal Ministry of Information', 'source_type' => 'official'],
            ['title' => 'Army record', 'url' => 'https://army.mil.ng/press/2', 'publisher' => 'Nigerian Army', 'source_type' => 'official'],
            ['title' => 'IPOB statement', 'url' => 'https://www.ipob.org/statements/u', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
                'public_url' => 'https://www.ohchr.org/en/statements/2026/12/enugu'],
        ] as $source) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), $source)->assertSessionHasNoErrors();
        }
        $sources = $article->sourceRecords()->get();
        foreach ([0, 1, 2] as $i) {
            $this->assertNull($sources[$i]->on_movement_site);
            $this->assertTrue($sources[$i]->isShownUnlinked($sources));
        }
        // Only the statement's own website, which is on the known list, is a movement's.
        $this->assertSame(['ipob.org'], \App\Models\ArticleSource::movementDomainsIn($sources));
        // Claims come only from a staff "Yes"; the known list is added where the wording is made.
        $this->assertSame([], \App\Models\ArticleSource::claimHostsIn($sources));

        $page = $this->get($article->url())->assertOk()
            ->assertSee('<a href="https://fmino.gov.ng/records/1" rel="noopener">Ministry record</a>', false)
            ->assertSee('<a href="https://army.mil.ng/press/2" rel="noopener">Army record</a>', false)
            ->assertSee('Public copy: <a href="https://www.ohchr.org/en/statements/2026/12/enugu" rel="noopener">ohchr.org</a>', false)
            ->assertSee('Nigerian Army statement on ESN (Other): “Army statement” (not linked)', false)
            ->getContent();
        $this->assertStringNotContainsString('on a website run by a movement', $page);
    }

    public function test_a_movement_leader_named_as_publisher_on_an_unlisted_outlet_needs_an_answer_and_claims_nothing(): void
    {
        // Final review of 3dbdfbe: saharareporters.com is not on the lists; "Nnamdi Kanu" as publisher makes the form ask.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        $kanu = ['title' => 'Kanu', 'url' => 'https://saharareporters.com/kanu', 'publisher' => 'Nnamdi Kanu', 'source_type' => 'media'];
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $kanu)->assertSessionHasErrors('on_movement_site');
        $this->signIn($owner)->post(route('admin.sources.store', $article), $kanu + ['on_movement_site' => '0'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Army report', 'url' => 'https://saharareporters.com/army',
            'publisher' => 'Sahara Reporters', 'source_type' => 'media'])->assertSessionHasNoErrors();

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Nnamdi Kanu (Media report): “Kanu” (not linked)', false)
            ->assertSee('<a href="https://saharareporters.com/army" rel="noopener">Army report</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('on a website run by a movement', $page);
        $this->assertStringNotContainsString('saharareporters.com/kanu', $page);
    }

    public function test_staff_answer_whether_a_movement_named_website_is_the_movements(): void
    {
        $owner = $this->staff(Role::Owner);
        $radio = ['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/a', 'publisher' => 'Radio Biafra', 'source_type' => 'media'];
        $sibling = ['title' => 'Other page', 'url' => 'https://news.biafra-voice.net/b', 'publisher' => 'Blog', 'source_type' => 'media'];

        // No answer: refused.
        $story = $this->story();
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $story), $radio)->assertSessionHasErrors('on_movement_site');
        $this->assertSame(0, $story->sourceRecords()->count());

        // "Yes": a staff mark, and the whole website is unlinked.
        $this->signIn($owner)->post(route('admin.sources.store', $story), $radio + ['on_movement_site' => '1'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $story), $sibling)->assertSessionHasNoErrors();
        $this->assertSame('staff', $story->sourceRecords()->firstOrFail()->movement_mark_by);
        $page = $this->get($story->url())->assertOk()
            ->assertSee('Radio Biafra (Media report), on a website run by a movement: “Bulletin” (not linked)', false)
            ->assertSee('Blog (Media report): “Other page” (not linked)', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);

        // "No": nothing marked; the source itself is unlinked, its website's other pages stay links.
        $other = $this->published($owner, $this->category('autonomist-movements'), ['slug' => 'answer-no-story', 'title' => 'Another story']);
        $this->signIn($owner)->post(route('admin.sources.store', $other), $radio + ['on_movement_site' => '0'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $other), $sibling)->assertSessionHasNoErrors();
        $this->assertNull($other->sourceRecords()->firstOrFail()->on_movement_site);
        $page = $this->get($other->url())->assertOk()
            ->assertSee('Radio Biafra (Media report): “Bulletin” (not linked)', false)
            ->assertSee('<a href="https://news.biafra-voice.net/b" rel="noopener">Other page</a>', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net/a', $page);
    }

    public function test_a_title_or_publisher_naming_a_movements_address_is_refused(): void
    {
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'Seen on ipob.org', 'url' => 'https://www.vanguardngr.com/x',
            'publisher' => 'Vanguard', 'source_type' => 'media'])
            ->assertSessionHasErrors(['title' => 'The title is shown to readers, but it names the address of a movement\'s website (ipob.org). Leave the address out.']);
        // A website the story's own sources show to be a movement's counts too.
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/a', 'publisher' => 'Radio Biafra',
            'source_type' => 'media', 'on_movement_site' => '1'])->assertSessionHasNoErrors();
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'Report', 'url' => 'https://www.vanguardngr.com/y',
            'publisher' => 'biafra-voice.net', 'source_type' => 'media'])
            ->assertSessionHasErrors(['publisher' => '"Publisher or originator" is shown to readers, but it names the address of a movement\'s website (biafra-voice.net). Leave the address out.']);
        $this->assertSame(1, $article->sourceRecords()->count());
    }

    public function test_older_marks_unlink_but_claim_only_on_a_listed_movement_website(): void
    {
        // Final review of f0f844a: records from before staff were asked (on_movement_site set, no mark_by) are unlink-only.
        $article = $this->story();
        foreach ([
            ['title' => 'Ministry copy', 'url' => 'https://fmino.gov.ng/ipob/1', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'],
            ['title' => 'Vanguard copy', 'url' => 'https://www.vanguardngr.com/ipob/2', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'],
            ['title' => 'Own site', 'url' => 'https://www.ipob.org/statements/3', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'],
            ['title' => 'Ministry page', 'url' => 'https://fmino.gov.ng/records/4', 'publisher' => 'Federal Ministry of Information', 'source_type' => 'official'],
        ] as $i => $row) {
            $article->sourceRecords()->create($row + ['on_movement_site' => true, 'position' => $i + 1]);
        }
        $article->sourceRecords()->create(['title' => 'Vanguard report', 'url' => 'https://www.vanguardngr.com/report/5', 'publisher' => 'Vanguard', 'source_type' => 'media', 'position' => 6]);
        app(\App\Services\ContentCache::class)->bump();

        $page = $this->get($article->url())->assertOk()
            ->assertSee('Statement by IPOB: “Ministry copy” (not linked)', false)
            ->assertSee('Statement by IPOB: “Vanguard copy” (not linked)', false)
            ->assertSee('Statement by IPOB on its own website: “Own site” (not linked)', false)
            ->assertSee('Federal Ministry of Information (Official record): “Ministry page” (not linked)', false)
            ->assertSee('<a href="https://www.vanguardngr.com/report/5" rel="noopener">Vanguard report</a>', false)
            ->getContent();
        $this->assertSame(1, substr_count($page, 'on its own website'));
        $this->assertStringNotContainsString('on a website run by a movement', $page);
        // Final review of 49161a7, finding 2: the ministry's own page is kept unlinked by an older mark, so its note is
        // neutral; the three statements keep the movement note.
        $this->assertSame(1, substr_count($page, 'Why it is not linked: we keep it unlinked as a precaution.'));
        $this->assertSame(3, substr_count($page, 'Why it is not linked: we do not link to the websites or statements of separatist and autonomist movements.'));
        // Still never removable: removing could make a movement's website a link again.
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'older-mark-draft']);
        $old = $draft->sourceRecords()->create(['title' => 'Old', 'url' => 'https://fmino.gov.ng/ipob/9', 'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        $this->signIn($owner)->from('/admin')->patch(route('admin.sources.movement-site', $old), ['on_movement_site' => '0'])->assertSessionHasErrors('on_movement_site');
        $this->assertTrue($old->fresh()->on_movement_site);
    }

    public function test_every_source_type_naming_a_movement_on_an_unlisted_website_needs_an_answer(): void
    {
        // Final review of f0f844a: statements always, and documents, interviews or any type whose publisher names a movement.
        $article = $this->story();
        $owner = $this->staff(Role::Owner);
        foreach ([
            ['title' => 'Statement', 'url' => 'https://biafra-voice.net/statement', 'publisher' => 'IPOB', 'source_type' => 'movement_statement'],
            ['title' => 'Statement by a new group', 'url' => 'https://biafra-voice.net/s2', 'publisher' => 'Eastern Committee', 'source_type' => 'movement_statement'],
            ['title' => 'Document', 'url' => 'https://biafra-voice.net/doc', 'publisher' => 'Radio Biafra', 'source_type' => 'document'],
            ['title' => 'Interview', 'url' => 'https://biafra-voice.net/interview', 'publisher' => 'Radio Biafra', 'source_type' => 'interview'],
        ] as $source) {
            $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), $source)->assertSessionHasErrors('on_movement_site');
        }
        $this->assertSame(0, $article->sourceRecords()->count());

        // "Yes" for the document: the website is the movement's, so a title naming it and a public copy on it are refused.
        $document = ['title' => 'Document', 'url' => 'https://biafra-voice.net/doc', 'publisher' => 'Radio Biafra', 'source_type' => 'document', 'on_movement_site' => '1'];
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'As read on biafra-voice.net'] + $document)
            ->assertSessionHasErrors(['title' => 'The title is shown to readers, but it names the address of a movement\'s website (biafra-voice.net). Leave the address out.']);
        $this->signIn($owner)->post(route('admin.sources.store', $article), $document)->assertSessionHasNoErrors();
        $this->signIn($owner)->from('/admin')->post(route('admin.sources.store', $article), ['title' => 'Statement', 'url' => 'https://www.ipob.org/statements/x',
            'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'public_url' => 'https://news.biafra-voice.net/copy'])->assertSessionHasErrors('public_url');
        // "No" for the interview marks nothing, but it sits on the exact website staff said "Yes" for, so readers are told.
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Interview', 'url' => 'https://biafra-voice.net/interview',
            'publisher' => 'Radio Biafra', 'source_type' => 'interview', 'on_movement_site' => '0'])->assertSessionHasNoErrors();
        $this->assertSame(2, $article->sourceRecords()->count());
        $page = $this->get($article->url())->assertOk()
            ->assertSee('Radio Biafra (Document), on a website run by a movement: “Document” (not linked)', false)
            ->assertSee('Radio Biafra (Interview), on a website run by a movement: “Interview” (not linked)', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);
    }

    public function test_a_refused_source_keeps_what_was_typed_and_never_fills_the_headline(): void
    {
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'refused-source-draft', 'title' => 'The real headline']);
        $edit = route('admin.edit', $draft);
        $this->signIn($owner)->from($edit)->post(route('admin.sources.store', $draft), ['title' => 'Radio bulletin', 'url' => 'https://biafra-voice.net/a',
            'publisher' => 'Radio Biafra', 'source_type' => 'media', '_source_form' => '1'])->assertRedirect($edit.'#add-source')->assertSessionHasErrors('on_movement_site');
        $html = $this->get($edit)->assertOk()
            ->assertSee('The source was not added. What you typed is still below:', false)
            ->assertSee('name="title" required maxlength="255" value="Radio bulletin"', false)
            ->assertSee('name="url" type="url" maxlength="2048" value="https://biafra-voice.net/a"', false)
            ->assertSee('name="publisher" maxlength="160" value="Radio Biafra"', false)
            ->assertSee('<option value="media" selected>', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/<input name="title" required maxlength="200" value="The real headline"/', $html);
        $this->assertStringNotContainsString('maxlength="200" value="Radio bulletin"', $html);
        $this->assertSame(0, $draft->sourceRecords()->count());
    }

    public function test_marking_a_website_later_is_refused_while_another_sources_text_names_its_address(): void
    {
        // Final review of 49161a7 (MV-10, the order things are added in): a title or publisher saved before the website was
        // marked was checked only then. Marking it (PATCH, or "Yes" on the form) is refused until those sources are fixed.
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'mark-order-draft']);
        $edit = route('admin.edit', $draft);
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Live from biafra-voice.net', 'url' => 'https://punchng.com/live',
            'publisher' => 'Punch', 'source_type' => 'media'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Report', 'url' => 'https://www.vanguardngr.com/y',
            'publisher' => 'biafra-voice.net', 'source_type' => 'media'])->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Document', 'url' => 'https://biafra-voice.net/x',
            'publisher' => 'Eastern Records', 'source_type' => 'document'])->assertSessionHasNoErrors();
        $document = $draft->sourceRecords()->where('title', 'Document')->firstOrFail();
        $message = 'This website cannot be marked as a movement\'s yet: its address (biafra-voice.net) is in text shown to readers about these sources: '
            .'“Live from biafra-voice.net” (title); “Report” (publisher). Remove them and add them again without the address, then mark the website.';

        // Path 1: the mark button (PATCH).
        $this->signIn($owner)->from($edit)->patch(route('admin.sources.movement-site', $document), ['on_movement_site' => '1'])
            ->assertSessionHasErrors(['on_movement_site' => $message]);
        $this->assertNull($document->fresh()->on_movement_site);

        // Path 2: "Yes" when adding another source on the same website.
        $this->signIn($owner)->from($edit)->post(route('admin.sources.store', $draft), ['title' => 'Second document', 'url' => 'https://news.biafra-voice.net/z',
            'publisher' => 'Eastern Records', 'source_type' => 'document', 'on_movement_site' => '1'])
            ->assertRedirect($edit.'#add-source')->assertSessionHasErrors(['on_movement_site' => $message]);
        $this->assertSame(3, $draft->sourceRecords()->count());

        // Once those sources are removed (and added again without the address), the website can be marked.
        foreach ($draft->sourceRecords()->whereIn('title', ['Live from biafra-voice.net', 'Report'])->get() as $source) {
            $this->signIn($owner)->delete(route('admin.sources.destroy', $source))->assertSessionHasNoErrors();
        }
        $this->signIn($owner)->post(route('admin.sources.store', $draft), ['title' => 'Live coverage', 'url' => 'https://punchng.com/live',
            'publisher' => 'Punch', 'source_type' => 'media'])->assertSessionHasNoErrors();
        $this->signIn($owner)->from($edit)->patch(route('admin.sources.movement-site', $document), ['on_movement_site' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('message', 'Source marked as on a movement\'s own website.');
        $this->assertTrue($document->fresh()->isStaffMarked());
    }

    public function test_on_a_public_story_the_mark_is_set_and_the_page_withholds_text_naming_the_address(): void
    {
        // A public story's sources cannot be removed, and refusing the mark would keep a movement's website a link: the
        // mark is set, and the page withholds the title or publisher that names the address (checked when shown).
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Live from biafra-voice.net', 'url' => 'https://punchng.com/live', 'publisher' => 'Punch', 'source_type' => 'media', 'position' => 1]);
        $article->sourceRecords()->create(['title' => 'Report', 'url' => 'https://www.vanguardngr.com/y', 'publisher' => 'biafra-voice.net', 'source_type' => 'media', 'position' => 2]);
        $document = $article->sourceRecords()->create(['title' => 'Document', 'url' => 'https://biafra-voice.net/x', 'publisher' => 'Eastern Records', 'source_type' => 'document', 'position' => 3]);

        $this->signIn($owner)->from('/admin')->patch(route('admin.sources.movement-site', $document), ['on_movement_site' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', 'Source marked as on a movement\'s own website. The story is public, so its sources stay; readers no longer see the movement website\'s address in: '
                .'“Live from biafra-voice.net” (title); “Report” (publisher). Add a correction if the change matters to readers.');
        $this->assertTrue($document->fresh()->isStaffMarked());

        $page = $this->get($article->url())->assertOk()
            ->assertSee('<a href="https://punchng.com/live" rel="noopener">Title withheld</a>', false)
            // Its publisher names a movement, so it is shown unlinked, and without the publisher that names the address.
            ->assertSee('(Media report): “Report” (not linked)', false)
            ->assertSee('Eastern Records (Document), on a website run by a movement: “Document” (not linked)', false)
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);
    }

    public function test_the_mark_label_in_the_editor_matches_whether_it_can_be_removed(): void
    {
        // Final review of 49161a7, finding 3: the label follows the same rule as the Remove button.
        $owner = $this->staff(Role::Owner);
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'mark-label-draft']);
        $draft->sourceRecords()->create(['title' => 'Listed', 'url' => 'https://www.ipob.org/s/1', 'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        $draft->sourceRecords()->create(['title' => 'Older on Vanguard', 'url' => 'https://www.vanguardngr.com/ipob/2', 'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 2]);
        $staff = $draft->sourceRecords()->create(['title' => 'Staff Yes', 'url' => 'https://biafra-voice.net/3', 'publisher' => 'Eastern Records', 'source_type' => 'document', 'position' => 3]);
        $staff->forceFill(['on_movement_site' => true, 'movement_mark_by' => 'staff'])->save();

        $html = $this->signIn($owner)->get(route('admin.edit', $draft))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'never linked (by rule)'));
        $this->assertSame(1, substr_count($html, 'never linked (older or newsroom mark, removable)'));
        $this->assertSame(1, substr_count($html, 'never linked (marked by staff)'));
        $this->assertSame(2, substr_count($html, 'Remove the movement-website mark'));
    }

    public function test_the_staff_correction_form_refuses_a_movement_address_and_older_notes_are_cut_on_the_page_and_previews(): void
    {
        // Round 8 of PR 62, item 3: the staff correction form had no address check (ipob.org is on the known list).
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Statement', 'url' => 'https://www.facebook.com/ipob/posts/1', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 1]);
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'The statement is at ipob.org/statements/x.'])
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a movement\'s website (ipob.org). Leave the address out.']);
        // Item 1's rule: never the page of a source readers see unlinked, with or without the scheme; the host alone is fine.
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'See https://www.facebook.com/ipob/posts/1 for the text.'])
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/1). Leave the address out.']);
        // Written another way: a trailing dot, a port, "//" or "/./"; a page known only by its query; Blogspot's country address.
        $article->sourceRecords()->create(['title' => 'Statement 2', 'url' => 'https://www.vanguardngr.com/?p=48211', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Statement 3', 'url' => 'https://radiobiafra.blogspot.com.ng/p/x', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 3]);
        foreach (['facebook.com./ipob/posts/1', 'facebook.com:443/ipob/posts/1', 'facebook.com//ipob/posts/1', 'facebook.com/./ipob/posts/1', 'FACEBOOK.COM/ipob/posts/1/',
            'vanguardngr.com/?p=48211', 'https://vanguardngr.com?p=48211', 'radiobiafra.blogspot.com.ng/p/x', 'radiobiafra.blogspot.com/p/x'] as $written) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])
                ->assertSessionHasErrors('note');
        }
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'The statement was also shared on facebook.com on Monday.'])
            ->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Vanguard (vanguardngr.com/?p=48212) reported it too.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $article->corrections()->count());
        // The story's free-text sources line is filtered the same way when shown.
        Article::query()->whereKey($article->id)->update(['sources' => 'Also see facebook.com/ipob/posts/1 and the Vanguard report.']);

        // Notes saved before these checks are cut where they are shown: the page, both previews and the corrections page.
        foreach (['The statement is at ipob.org/statements/x.', 'Reprinted at facebook.com/ipob/posts/1, then removed.', 'Spelled out as ipob dot org on Monday.'] as $note) {
            \App\Models\Correction::query()->create(['article_id' => $article->id, 'user_id' => $owner->id, 'type' => 'clarification', 'note' => $note, 'published_at' => now()]);
        }
        app(\App\Services\ContentCache::class)->bump();
        $shared = \Illuminate\Support\Facades\URL::temporarySignedRoute('preview.shared', now()->addHour(), ['article' => $article->id, 'rev' => $article->revision]);
        foreach ([$article->url(), route('admin.preview', $article), $shared, route('corrections')] as $url) {
            $page = $this->get($url)->assertOk()
                ->assertSee('The statement is at [address not shown]', false)
                ->assertSee('Reprinted at [address not shown], then removed.', false)
                ->assertSee(\App\Services\Newsroom\ReaderText::WITHHELD_NOTE, false)
                ->assertSee('The statement was also shared on facebook.com on Monday.', false)
                ->getContent();
            if ($url !== route('corrections')) {
                $this->assertStringContainsString('Also see [address not shown] and the Vanguard report.', $page, $url);
            }
            foreach (['ipob.org', 'ipob dot org', 'facebook.com/ipob'] as $needle) {
                $this->assertStringNotContainsString($needle, $page, $url);
            }
        }
    }

    public function test_an_address_inside_a_linked_sources_own_address_is_refused_and_never_drawn_as_a_link(): void
    {
        // Round 8 of PR 62, item 4: the path, query and fragment of a source's own address were never checked.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        foreach (['https://punchng.com/live?via=ipob.org', 'https://punchng.com/live#ipob.org', 'https://punchng.com/ipob.org/live', 'https://ipob.org.punchng-mirror.com/live',
            'https://punchng.com/live?via=ipob%252Eorg', 'https://ipob.org@punchng.com/live', 'https://punchng.com:99999/live?via=ipob.org'] as $url) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Live coverage', 'url' => $url, 'publisher' => 'Punch', 'source_type' => 'media'])
                ->assertSessionHasErrors(['url' => 'This address names the website ipob.org, which is run by a separatist or autonomist movement, in its path, query or name. Give the page\'s address without it (leave out tracking or "via" parts).']);
        }
        $this->assertSame(0, $article->sourceRecords()->count());

        // Saved before the website was marked: linked until then, unlinked (with the neutral note) once it is.
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Live coverage', 'url' => 'https://punchng.com/live2?via=biafra-voice.net',
            'publisher' => 'Punch', 'source_type' => 'media'])->assertSessionHasNoErrors();
        app(\App\Services\ContentCache::class)->bump();
        $this->get($article->url())->assertOk()->assertSee('<a href="https://punchng.com/live2?via=biafra-voice.net" rel="noopener">Live coverage</a>', false);
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Document', 'url' => 'https://biafra-voice.net/x',
            'publisher' => 'Eastern Records', 'source_type' => 'document', 'on_movement_site' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', 'Source added. The story is public, so its sources stay; readers no longer see the movement website\'s address in: '
                .'“Live coverage” (address). Add a correction if the change matters to readers.');
        app(\App\Services\ContentCache::class)->bump();
        $page = $this->get($article->url())->assertOk()
            ->assertSee('Punch (Media report): “Live coverage” (not linked)', false)
            ->assertSee('Why it is not linked: we keep it unlinked as a precaution.')
            ->getContent();
        $this->assertStringNotContainsString('biafra-voice.net', $page);

        // On a draft the mark is refused, naming the source whose address carries it.
        $draft = $this->article($owner, $this->category('autonomist-movements'), ['slug' => 'carried-address-draft']);
        $draft->sourceRecords()->create(['title' => 'Live coverage', 'url' => 'https://punchng.com/live2?via=biafra-voice.net', 'publisher' => 'Punch', 'source_type' => 'media', 'position' => 1]);
        $document = $draft->sourceRecords()->create(['title' => 'Document', 'url' => 'https://biafra-voice.net/x', 'publisher' => 'Eastern Records', 'source_type' => 'document', 'position' => 2]);
        $this->signIn($owner)->from(route('admin.edit', $draft))->patch(route('admin.sources.movement-site', $document), ['on_movement_site' => '1'])
            ->assertSessionHasErrors(['on_movement_site' => 'This website cannot be marked as a movement\'s yet: its address (biafra-voice.net) is in text shown to readers about this source: '
                .'“Live coverage” (address). Remove it and add it again without the address, then mark the website.']);
    }
}
