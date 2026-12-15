<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Correction;
use App\Models\FactCheck;
use App\Models\LiveUpdate;
use App\Services\ContentCache;
use App\Services\Newsroom\ReaderText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Follow-up review of PR 62 (MV-10: readers never see a movement website's address, nor the address of a source we do not
 * link): the fact check's "where the claim was made" link and live updates had no address check, a page on
 * m.facebook.com was not the same page as on facebook.com, and a second source could link the page another source keeps
 * unlinked. Each is checked when it is saved and again when it is shown (ReaderText, the one check for text readers see).
 */
class ReaderTextFollowUpTest extends TestCase
{
    use RefreshDatabase;

    /** A public story of $kind with a movement's statement readers see unlinked, at the mobile address of a Facebook post. */
    private function story(string $kind = 'news', string $slug = 'ipob-follow-up'): Article
    {
        $article = $this->published($this->staff(), $this->category('autonomist-movements'), ['slug' => $slug, 'kind' => $kind, 'title' => 'IPOB says members were arrested']);
        $article->sourceRecords()->create(['title' => 'Statement on the Enugu arrests', 'url' => 'https://m.facebook.com/ipob/posts/2', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 1]);

        return $article;
    }

    private function page(Article $article): string
    {
        app(ContentCache::class)->bump();

        return (string) $this->get($article->url())->assertOk()->getContent();
    }

    public function test_a_fact_checks_claim_link_and_text_never_lead_to_a_movement_website_or_an_unlinked_page(): void
    {
        // Item 1 (blocker): claim_url had no check; the page drew it as a link and the ClaimReview data carried it.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('fact-check', 'checked-ipob-claim');
        $verdict = ['claim' => 'Members were arrested in Enugu', 'claimant' => 'IPOB', 'rating' => 'false', 'rating_explanation' => 'Police records show no arrests.'];
        $url = route('admin.factcheck.save', $article);

        $this->signIn($owner)->put($url, $verdict + ['claim_url' => 'https://www.ipob.org/statements/enugu'])
            ->assertSessionHasErrors(['claim_url' => 'This address is shown to readers as a link ("where the claim was made"), but it names the address of a movement\'s website (ipob.org). We never link to it: leave it empty; readers are told who made the claim and when.']);
        $this->signIn($owner)->put($url, $verdict + ['claim_url' => 'https://web.facebook.com/ipob/posts/2'])
            ->assertSessionHasErrors(['claim_url' => 'This address is shown to readers as a link ("where the claim was made"), but it names the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/2). We never link to it: leave it empty; readers are told who made the claim and when.']);
        foreach (['https://punchng.com/live?via=ipob.org', 'https://punchng.com/live?via=ipob%252Eorg', 'https://ipob.org@punchng.com/live'] as $carried) {
            $this->signIn($owner)->put($url, $verdict + ['claim_url' => $carried])->assertSessionHasErrors('claim_url');
        }
        $this->signIn($owner)->put($url, ['claim' => 'Posted at ipob.org/statements/enugu'] + $verdict)
            ->assertSessionHasErrors(['claim' => 'The claim is shown to readers, but it names the address of a movement\'s website (ipob.org). Leave the address out.']);
        $this->signIn($owner)->put($url, ['rating_explanation' => 'See facebook.com/ipob/posts/2 for the post.'] + $verdict)
            ->assertSessionHasErrors('rating_explanation');
        $this->assertSame(0, FactCheck::query()->count());

        $this->signIn($owner)->put($url, $verdict + ['claim_url' => 'https://punchng.com/2026/12/ipob-claim'])->assertSessionHasNoErrors();
        FactCheck::query()->where('article_id', $article->id)->update(['checked_by' => $owner->id, 'checked_at' => now()]);
        $this->assertStringContainsString('(<a href="https://punchng.com/2026/12/ipob-claim" rel="noopener nofollow">where the claim was made</a>)', $this->page($article));

        // Saved before this check (or a website marked later): never a link, never in the page's data, the text cut.
        FactCheck::query()->where('article_id', $article->id)->update(['claim_url' => 'https://www.ipob.org/statements/enugu',
            'claim' => 'Members were arrested, it said at ipob.org/statements/enugu', 'rating_explanation' => 'The post at web.facebook.com/ipob/posts/2 was removed.']);
        $page = $this->page($article);
        $this->assertStringContainsString('(the page where the claim was made is not linked)', $page);
        $this->assertStringContainsString('Members were arrested, it said at [address not shown]', $page);
        $this->assertStringContainsString('The post at [address not shown] was removed.', $page);
        $this->assertStringContainsString('"@type":"ClaimReview"', $page);
        $this->assertStringNotContainsString('"appearance"', $page);
        foreach (['ipob.org', 'facebook.com/ipob'] as $needle) {
            $this->assertStringNotContainsString($needle, $page);
        }
    }

    public function test_a_live_update_never_names_or_links_a_movement_website_or_an_unlinked_page(): void
    {
        // Item 2: only the length was checked; a body became a live link and a headline was shown as written.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('live', 'ipob-live');
        $url = route('admin.live.store', $article);

        $this->signIn($owner)->post($url, ['body' => 'IPOB posted a statement: <https://www.ipob.org/statements/enugu>'])
            ->assertSessionHasErrors(['body' => 'The update is shown to readers, but it names the address of a movement\'s website (ipob.org). Leave the address out, and do not link to it.']);
        $this->signIn($owner)->post($url, ['headline' => 'See ipob.org', 'body' => 'IPOB posted a statement.'])
            ->assertSessionHasErrors(['headline' => 'The headline is shown to readers, but it names the address of a movement\'s website (ipob.org). Leave the address out, and do not link to it.']);
        $this->signIn($owner)->post($url, ['body' => 'The [post](https://www.facebook.com/ipob/posts/2) was removed.'])
            ->assertSessionHasErrors(['body' => 'The update is shown to readers, but it names the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/2). Leave the address out, and do not link to it.']);
        $this->signIn($owner)->post($url, ['body' => 'Punch has [the report](https://punchng.com/live?via=ipob.org).'])->assertSessionHasErrors('body');
        $this->assertSame(0, $article->liveUpdates()->count());
        $this->signIn($owner)->post($url, ['headline' => 'Police respond', 'body' => 'Punch has [the report](https://punchng.com/2026/12/enugu).'])->assertSessionHasNoErrors();

        // Saved before this check: cut on the page and in its data; a link left to such an address is plain text.
        foreach ([['See ipob.org', 'IPOB posted a statement: <https://www.ipob.org/statements/enugu>'],
            [null, 'The [post](https://web.facebook.com/ipob/posts/2) was removed.'],
            [null, 'It was spelled out as ipob dot org on Monday.']] as [$headline, $body]) {
            LiveUpdate::query()->create(['article_id' => $article->id, 'user_id' => $owner->id, 'headline' => $headline, 'body' => $body, 'posted_at' => now()]);
        }
        $page = $this->page($article);
        $this->assertStringContainsString('href="https://punchng.com/2026/12/enugu">the report</a>', $page);
        $this->assertStringContainsString('<h3>See [address not shown]</h3>', $page);
        // A body that names one is withheld in full: cutting words out of Markdown breaks its links (N2).
        $this->assertSame(3, substr_count(strip_tags(preg_replace('#<script\b.*?</script>#s', '', $page)), ReaderText::WITHHELD_UPDATE));
        $this->assertStringNotContainsString('[address not shown])', $page);
        $this->assertStringContainsString('"@type":"LiveBlogPosting"', $page);
        foreach (['ipob.org', 'ipob dot org', 'facebook.com/ipob'] as $needle) {
            $this->assertStringNotContainsString($needle, $page);
        }
        // A link only the renderer reads is still drawn as plain text (ReaderText::unlinkHtml).
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        $this->assertSame('<p>See <a href="https://punchng.com/a">Punch</a> and here.</p>',
            $reader->unlinkHtml('<p>See <a href="https://punchng.com/a">Punch</a> and <a href="https://ipob&#46;org/x">here</a>.</p>'));
    }

    public function test_every_written_form_of_an_unlinked_page_is_the_same_page(): void
    {
        // Item 3: a source at m.facebook.com gave only "m.facebook.com/ipob/posts/2"; facebook.com, www. and web. passed.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        foreach (['facebook.com/ipob/posts/2', 'www.facebook.com/ipob/posts/2', 'https://web.facebook.com/ipob/posts/2', 'mbasic.facebook.com/ipob/posts/2'] as $written) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])
                ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/2). Leave the address out.']);
        }
        // Another post, and the website, may be named.
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'An earlier post (facebook.com/ipob/posts/23) said the same; see facebook.com.'])
            ->assertSessionHasNoErrors();
        // Stored before: cut where shown.
        Correction::query()->create(['article_id' => $article->id, 'user_id' => $owner->id, 'type' => 'clarification', 'note' => 'Shared from web.facebook.com/ipob/posts/2 too.', 'published_at' => now()]);
        $page = $this->page($article);
        $this->assertStringContainsString('Shared from [address not shown] too.', $page);
        $this->assertDoesNotMatchRegularExpression('#facebook\.com/ipob/posts/2(?!\d)#', $page);
    }

    public function test_a_linked_copy_of_a_page_shown_unlinked_is_refused_and_never_drawn_as_a_link(): void
    {
        // Item 4: a second source (a media report) at the address of the unlinked statement was accepted and linked.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        foreach (['https://m.facebook.com/ipob/posts/2', 'https://www.facebook.com/ipob/posts/2', 'https://web.facebook.com/ipob/posts/2/'] as $copy) {
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Report on the statement', 'url' => $copy, 'publisher' => 'Daily Report', 'source_type' => 'media'])
                ->assertSessionHasErrors(['url' => 'This is the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/2), so it is never shown as a link. Leave the address out: readers can find the page from the details of that source.']);
        }
        $this->assertSame(1, $article->sourceRecords()->count());
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Another post', 'url' => 'https://www.facebook.com/ipob/posts/23', 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasNoErrors();

        // Stored some other way (or in the other order): shown unlinked, with the neutral note.
        $article->sourceRecords()->create(['title' => 'Report on the statement', 'url' => 'https://www.facebook.com/ipob/posts/2?mibextid=abc', 'publisher' => 'Daily Report',
            'source_type' => 'media', 'position' => 3]);
        $page = $this->page($article);
        $this->assertStringContainsString('Daily Report (Media report): “Report on the statement” (not linked)', $page);
        $this->assertStringContainsString('Why it is not linked: we keep it unlinked as a precaution.', $page);
        $this->assertStringContainsString('<a href="https://www.facebook.com/ipob/posts/23" rel="noopener">Another post</a>', $page);
        $this->assertStringNotContainsString('facebook.com/ipob/posts/2"', $page);
        $this->assertStringNotContainsString('facebook.com/ipob/posts/2?', $page);
    }

    public function test_a_dot_written_with_spaces_is_a_dot_but_a_sentence_break_is_not(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        foreach (['It was at ipob . org on Monday.', 'It was at ipob .org on Monday.', 'It was at ipob. org on Monday.'] as $note) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => $note])
                ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a movement\'s website (ipob.org). Leave the address out.']);
        }
        foreach (['A statement came from IPOB. Organisers met later.', 'A statement came from IPOB. organisers met later.'] as $note) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => $note])->assertSessionHasNoErrors();
        }
    }

    /** A source at www.facebook.com, so the page term is the same before and after the change of item 3. */
    private function storyWithPost(): Article
    {
        $article = $this->published($this->staff(), $this->category('autonomist-movements'), ['slug' => 'ipob-post-five']);
        $article->sourceRecords()->create(['title' => 'Statement', 'url' => 'https://www.facebook.com/ipob/posts/5', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 1]);

        return $article;
    }

    public function test_dot_dot_segments_are_read_as_a_browser_reads_them(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->storyWithPost();
        foreach (['facebook.com/x/../ipob/posts/5', 'facebook.com/ipob/posts/x/../5', 'https://facebook.com/ipob/./x/../posts/5'] as $written) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])
                ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/5). Leave the address out.']);
        }
        $this->assertSame(['facebook.com/a/c'], ReaderText::pagesOf('https://facebook.com/a/b/../c/.'));
    }

    public function test_a_source_title_naming_the_page_with_a_port_or_encoded_slashes_is_withheld(): void
    {
        // ArticleSource::readerText uses ReaderText's own check (ports, trailing dots, "%2F").
        $article = $this->storyWithPost();
        $article->sourceRecords()->create(['title' => 'Copy at facebook.com:443/ipob%2Fposts%2F5', 'publisher' => 'Archive', 'source_type' => 'document', 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Mirror at facebook.com./ipob/posts/5', 'publisher' => 'Archive', 'source_type' => 'document', 'position' => 3]);
        $page = $this->page($article);
        $this->assertSame(2, substr_count($page, 'Title withheld'));
        $this->assertStringNotContainsString('ipob%2Fposts', $page);
        $this->assertStringNotContainsString('facebook.com./ipob', $page);
    }

    public function test_a_page_known_by_its_query_is_labelled_a_page_not_a_movement_website(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Statement 2', 'url' => 'https://www.vanguardngr.com/?p=48211', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Vanguard (vanguardngr.com?p=48211) carried it.'])
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (vanguardngr.com?p=48211). Leave the address out.']);
        // The newsroom's correction route uses the same label (NewsroomController::refuseMovementAddress).
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        $this->assertTrue($reader->isPage('vanguardngr.com?p=48211'));
        $this->assertFalse($reader->isPage('ipob.org'));
    }

    public function test_a_page_behind_a_script_is_picked_by_its_query_and_never_cuts_every_link_to_the_script(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Video statement', 'url' => 'https://www.youtube.com/watch?list=PL1&v=AbC123xyz&t=5&utm_source=share', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $store = fn (string $note) => $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => $note]);

        // Another video, one whose id only starts the same, and the playlist the video is in, may be named.
        $store('Background in youtube.com/watch?v=Other999, youtube.com/watch?v=AbC123xyz_2 and youtube.com/playlist?list=PL1, on youtube.com.')->assertSessionHasNoErrors();
        // Another video of the same playlist is another page: it stays a link.
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Police video', 'url' => 'https://www.youtube.com/watch?v=Police42&list=PL1',
            'publisher' => 'Daily Report', 'source_type' => 'media'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('<a href="https://www.youtube.com/watch?v=Police42&amp;list=PL1" rel="noopener">Police video</a>', $this->page($article));
        foreach (['Watch it at youtube.com/watch?t=9&v=AbC123xyz.', 'Watch it at m.youtube.com/watch?v=AbC123xyz&list=L1.'] as $note) {
            $store($note)->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (youtube.com/watch?v=abc123xyz). Leave the address out.']);
        }
    }

    public function test_a_forum_topic_is_a_page_and_a_script_without_one_is_kept_whole(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Forum post', 'url' => 'https://forum.example.org/viewtopic.php?t=123', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 3]);
        $store = fn (string $note) => $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => $note]);

        $store('See youtube.com/watch?v=Other999 and forum.example.org/viewtopic.php?t=999.')->assertSessionHasNoErrors();
        $store('See forum.example.org/viewtopic.php?t=123.')
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (forum.example.org/viewtopic.php?t=123). Leave the address out.']);
        // A kind of page with no parameter that picks one is no one's page (third review of PR 64, F4); a script with
        // another name keeps its path.
        $this->assertSame([], ReaderText::pagesOf('https://www.youtube.com/watch?si=share1'));
        $this->assertSame(['forum.example.org/ipob-statement.php'], ReaderText::pagesOf('https://forum.example.org/ipob-statement.php'));
    }

    public function test_links_left_in_a_live_update_are_unwrapped_only_when_they_may_not_be_shown(): void
    {
        $reader = ReaderText::forSources($this->story()->sourceRecords()->get());
        $html = '<p><a href="#update-2">earlier</a>, <a href="/politics">Politics</a>, <a href="https://punchng.com/a">Punch</a>, <a href="https://m.facebook.com/ipob/posts/2">post</a></p>';
        $this->assertSame('<p><a href="#update-2">earlier</a>, <a href="/politics">Politics</a>, <a href="https://punchng.com/a">Punch</a>, post</p>', $reader->unlinkHtml($html));
    }

    public function test_a_text_withheld_in_full_says_so(): void
    {
        // The note is replaced in full, so it no longer says "Part of this note".
        $this->assertStringStartsWith('This note is not shown', ReaderText::WITHHELD_NOTE);
    }

    public function test_an_accounts_own_page_named_with_a_common_word_keeps_its_term(): void
    {
        // R1: "videos", "photos" and the like at the end of an account's path made the page lose its term.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Videos', 'url' => 'https://www.facebook.com/ipob/videos', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Channel', 'url' => 'https://www.youtube.com/@RadioBiafraLondon/videos', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 3]);
        foreach (['facebook.com/ipob/videos' => 'facebook.com/ipob/videos', 'm.youtube.com/@RadioBiafraLondon/videos' => 'youtube.com/@radiobiafralondon/videos'] as $written => $term) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'See '.$written.' for more.'])
                ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked ('.$term.'). Leave the address out.']);
        }
    }

    public function test_the_page_check_runs_once_per_list_of_sources(): void
    {
        // R2: every source compared itself with every other source, each time with the regex checks (6 s for 60 sources).
        $article = $this->story();
        for ($i = 2; $i <= 60; $i++) {
            $article->sourceRecords()->create(['title' => 'Report '.$i, 'url' => 'https://punchng.com/report-'.$i, 'publisher' => 'Punch', 'source_type' => 'media', 'position' => $i]);
        }
        $sources = $article->sourceRecords()->get();
        $domains = \App\Models\ArticleSource::movementDomainsIn($sources);
        \App\Models\ArticleSource::$ownChecks = 0;
        $unlinked = $sources->filter(fn ($source) => $source->isShownUnlinked($sources, $domains))->count();
        $reader = ReaderText::forSources($sources);
        $this->assertSame(1, $unlinked);
        $this->assertSame(['facebook.com/ipob/posts/2', 'm.facebook.com/ipob/posts/2', 'facebook.com/permalink.php?story_fbid=2', 'facebook.com/story.php?story_fbid=2'], $reader->paths);
        // Once per source (third review of PR 64, F3).
        $this->assertLessThanOrEqual(60, \App\Models\ArticleSource::$ownChecks);
    }

    public function test_a_page_behind_a_platform_path_keeps_the_parameter_that_picks_it(): void
    {
        // R3: facebook.com/watch/live/?ref=watch_permalink&v=123 gave "facebook.com/watch/live", refusing every live video.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Live video', 'url' => 'https://www.facebook.com/watch/live/?ref=watch_permalink&v=123', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $store = fn (string $note) => $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => $note]);
        $store('Channels TV streamed it at facebook.com/watch/live/?v=555.')->assertSessionHasNoErrors();
        $store('It was streamed at facebook.com/watch/live/?v=123.')
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (facebook.com/watch/live/?v=123). Leave the address out.']);
    }

    public function test_a_blog_named_like_a_mobile_label_is_its_own_website(): void
    {
        // R4: mobile.substack.com folded into substack.com, so every blog's /p/x was the same page.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Post', 'url' => 'https://mobile.substack.com/p/x', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Another writer (someone.substack.com/p/x) said so.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['mobile.substack.com/p/x'], ReaderText::pagesOf('https://mobile.substack.com/p/x'));
        $this->assertSame(['en.wikipedia.org/wiki/ipob', 'en.m.wikipedia.org/wiki/ipob'], ReaderText::pagesOf('https://en.m.wikipedia.org/wiki/IPOB'));
    }

    public function test_platform_spellings_of_one_video_post_or_story_are_one_page(): void
    {
        // P1: youtu.be, /shorts/, x.com and twitter.com, permalink.php and story.php.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('fact-check', 'platform-spellings');
        foreach ([['https://www.youtube.com/watch?v=AbC123xyz', 2], ['https://x.com/ipob/status/77', 3], ['https://www.facebook.com/permalink.php?story_fbid=55&id=9', 4]] as [$url, $position]) {
            $article->sourceRecords()->create(['title' => 'Statement '.$position, 'url' => $url, 'publisher' => 'IPOB',
                'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => $position]);
        }
        foreach (['youtu.be/AbC123xyz', 'https://youtu.be/AbC123xyz?si=x', 'youtube.com/shorts/AbC123xyz', 'youtube.com/embed/AbC123xyz', 'youtube.com/live/AbC123xyz',
            'twitter.com/ipob/status/77', 'mobile.twitter.com/ipob/status/77', 'x.com/i/web/status/77', 'm.facebook.com/story.php?story_fbid=55&id=9'] as $written) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])
                ->assertSessionHasErrors('note');
        }
        $verdict = ['claim' => 'Members were arrested', 'claimant' => 'IPOB', 'rating' => 'false', 'rating_explanation' => 'No records.'];
        $this->signIn($owner)->put(route('admin.factcheck.save', $article), $verdict + ['claim_url' => 'https://youtu.be/AbC123xyz?si=x'])->assertSessionHasErrors('claim_url');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Clip', 'url' => 'https://youtu.be/AbC123xyz', 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        // Stored before: a short-video spelling of the same video is shown unlinked.
        $article->sourceRecords()->create(['title' => 'Short', 'url' => 'https://www.youtube.com/shorts/AbC123xyz', 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 5]);
        $page = $this->page($article);
        $this->assertStringContainsString('Daily Report (Media report): “Short” (not linked)', $page);
        $this->assertStringNotContainsString('shorts/AbC123xyz', $page);

        $live = $this->story('live', 'platform-spellings-live');
        $live->sourceRecords()->create(['title' => 'Video', 'url' => 'https://www.youtube.com/watch?v=AbC123xyz', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => false, 'position' => 2]);
        $this->signIn($owner)->post(route('admin.live.store', $live), ['body' => 'Watch [the video](https://youtu.be/AbC123xyz).'])->assertSessionHasErrors('body');
    }

    public function test_a_public_copy_is_never_the_page_of_another_source_shown_unlinked(): void
    {
        // P2: the public copy was never compared with the story's other unlinked sources.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'public_url' => 'https://www.facebook.com/ipob/posts/2'])
            ->assertSessionHasErrors(['public_url' => 'This public copy cannot be linked: it is the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/2).']);
        $this->assertSame(1, $article->sourceRecords()->count());
        $article->sourceRecords()->create(['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement', 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => true, 'public_url' => 'https://web.facebook.com/ipob/posts/2', 'position' => 2]);
        $page = $this->page($article);
        $this->assertStringNotContainsString('Public copy', $page);
        $this->assertStringNotContainsString('facebook.com/ipob/posts/2', $page);
    }

    public function test_a_live_update_is_checked_as_readers_see_it_once_drawn(): void
    {
        // P3: Markdown split the address ("ipob`.`org"); the drawn text joined it back.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('live', 'markdown-split');
        foreach (['It is at ipob`.`org.', 'See [ip**ob.org**](https://punchng.com/x).', 'At facebook.com/ipob/*posts*/2 today.', 'Read *ipob*.org.'] as $body) {
            $this->signIn($owner)->post(route('admin.live.store', $article), ['body' => $body])->assertSessionHasErrors('body');
        }
        $this->signIn($owner)->post(route('admin.live.store', $article), ['body' => 'Police **confirmed** the arrests.'])->assertSessionHasNoErrors();
        LiveUpdate::query()->create(['article_id' => $article->id, 'user_id' => $owner->id, 'body' => 'Read *ipob*.org today.', 'posted_at' => now()]);
        $page = $this->page($article);
        $this->assertStringContainsString('Police <strong>confirmed</strong> the arrests.', $page);
        $this->assertSame(1, substr_count(strip_tags(preg_replace('#<script\b.*?</script>#s', '', $page)), ReaderText::WITHHELD_UPDATE));
        $this->assertStringNotContainsString('<em>ipob</em>', $page);
    }

    public function test_a_claim_withheld_in_full_leaves_the_claim_review_out(): void
    {
        // N1: the ClaimReview carried "This note is not shown..." as the claim and its author.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('fact-check', 'withheld-claim');
        FactCheck::query()->create(['article_id' => $article->id, 'claim' => 'It was spelled ipob dot org', 'claimant' => 'IPOB', 'rating' => 'false',
            'rating_explanation' => 'No records.', 'checked_by' => $owner->id, 'checked_at' => now()]);
        $page = $this->page($article);
        $this->assertStringContainsString(ReaderText::WITHHELD_NOTE, $page);
        $this->assertStringNotContainsString('"@type":"ClaimReview"', $page);
        $this->assertStringNotContainsString('ipob dot org', $page);

        FactCheck::query()->where('article_id', $article->id)->update(['claim' => 'Members were arrested', 'claimant' => 'Spokesman of ipob dot org']);
        $page = $this->page($article);
        $this->assertStringContainsString('"@type":"ClaimReview"', $page);
        $this->assertStringNotContainsString('"name":"'.ReaderText::WITHHELD_NOTE, $page);
        $this->assertStringNotContainsString('"@type":"Thing"', $page);
    }

    public function test_a_staff_profile_link_never_leads_to_a_movement_website_or_an_unlinked_page(): void
    {
        // Staff profile links were checked only for https, and showed as live links on /authors/{slug} and in sameAs.
        $this->story(); // a story keeps the post at m.facebook.com/ipob/posts/2 unlinked
        $marked = $this->published($this->staff(), $this->category('autonomist-movements'), ['slug' => 'marked-site']);
        $marked->sourceRecords()->create(['title' => 'Statement', 'url' => 'https://biafra-voice.example/statement', 'publisher' => 'Biafra Voice',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 1]);
        $writer = $this->staff(Role::Author);
        $save = fn (string $url, string $label = 'Me') => $this->signIn($writer)->put(route('admin.account.update'), ['name' => $writer->name, 'links' => [['label' => 'Site', 'url' => 'https://punchng.com/columns/me'], ['label' => $label, 'url' => $url]]]);

        foreach (['https://www.ipob.org/team', 'https://biafra-voice.example/about', 'https://punchng.com/me?via=ipob.org', 'https://web.facebook.com/ipob/posts/2', 'https://www.facebook.com/ipob/posts/2/'] as $refused) {
            $save($refused)->assertSessionHasErrors('links.1.url');
        }
        $save('https://www.facebook.com/ipob/posts/2')
            ->assertSessionHasErrors(['links.1.url' => 'This link is shown to readers on your profile, but it is the address of a source readers see unlinked on one of our stories (facebook.com/ipob/posts/2). We never link to it: leave it out.']);
        $save('https://x.com/me', 'ipob.org')->assertSessionHasErrors('links.1.label');
        $save('https://x.com/me')->assertSessionHasNoErrors();
        $this->assertSame('https://x.com/me', $writer->fresh()->profile_links[1]['url']);

        // Saved before a website was marked (or by another path): left off the page and out of sameAs.
        $writer->forceFill(['profile_links' => [['label' => 'Columns', 'url' => 'https://punchng.com/columns/me'], ['label' => 'Old post', 'url' => 'https://m.facebook.com/ipob/posts/2'],
            ['label' => 'Old site', 'url' => 'https://ipob.org/'], ['label' => 'Voice', 'url' => 'https://biafra-voice.example/']]])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'writers-story']);
        app(ContentCache::class)->bump();
        $page = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="https://punchng.com/columns/me"', $page);
        foreach (['facebook.com/ipob', 'ipob.org', 'biafra-voice.example', 'Old post'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $page);
        }
    }

    /** A public story with a movement's statement readers see unlinked at $url. */
    private function storyCiting(string $url, string $slug, string $kind = 'news'): Article
    {
        $article = $this->published($this->staff(), $this->category('autonomist-movements'), ['slug' => $slug, 'kind' => $kind, 'title' => 'Statement '.$slug]);
        $article->sourceRecords()->create(['title' => 'Statement', 'url' => $url, 'publisher' => 'IPOB', 'source_type' => 'movement_statement',
            'on_movement_site' => false, 'position' => 1]);

        return $article;
    }

    public function test_x_and_twitter_spellings_of_one_post_are_one_page_on_every_surface(): void
    {
        // B1: x.com was twitter.com only for a second source; text, links, claims and live updates missed it.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://twitter.com/ipobusa/status/1730000000000000001', 'x-twitter', 'fact-check');
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        foreach (['x.com/i/status/1730000000000000001', 'https://x.com/somebody/status/1730000000000000001?s=20', 'mobile.x.com/ipobusa/status/1730000000000000001'] as $written) {
            $this->assertNotNull($reader->named('See '.$written.'.'), $written);
            $this->assertFalse($reader->mayLink(str_starts_with($written, 'https://') ? $written : 'https://'.$written), $written);
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])
                ->assertSessionHasErrors('note');
        }
        $verdict = ['claim' => 'Members were arrested', 'claimant' => 'IPOB', 'rating' => 'false', 'rating_explanation' => 'No records.'];
        $this->signIn($owner)->put(route('admin.factcheck.save', $article), $verdict + ['claim_url' => 'https://x.com/i/status/1730000000000000001'])->assertSessionHasErrors('claim_url');
        // Another post may be named.
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Police replied at x.com/policeng/status/1730000000000000002.'])
            ->assertSessionHasNoErrors();

        $live = $this->storyCiting('https://x.com/i/status/99887766', 'x-twitter-live', 'live');
        $this->signIn($owner)->post(route('admin.live.store', $live), ['body' => 'He posted [this](https://twitter.com/ipobusa/status/99887766).'])->assertSessionHasErrors('body');
        $this->signIn($owner)->post(route('admin.live.store', $live), ['body' => 'He posted at twitter.com/ipobusa/status/99887766 today.'])->assertSessionHasErrors('body');
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string}> */
    public static function platformSpellings(): array
    {
        return [
            'fb.com' => ['https://www.facebook.com/ipob/posts/123456', ['fb.com/ipob/posts/123456', 'https://m.fb.com/ipob/posts/123456'], 'fb.com/ipob/posts/123457'],
            'telegram' => ['https://t.me/ipobchannel/55', ['t.me/s/ipobchannel/55', 'telegram.me/ipobchannel/55'], 't.me/ipobchannel/56'],
            'facebook video' => ['https://www.facebook.com/ipob/videos/987654321', ['facebook.com/watch/?v=987654321', 'facebook.com/video.php?v=987654321',
                'facebook.com/watch/live/?v=987654321', 'facebook.com/channelstv/videos/987654321'], 'facebook.com/watch/?v=987654322'],
            'facebook post by page id' => ['https://www.facebook.com/100064/posts/777888', ['facebook.com/permalink.php?story_fbid=777888&id=100064'], 'facebook.com/permalink.php?story_fbid=777889&id=100064'],
            'facebook permalink' => ['https://www.facebook.com/permalink.php?story_fbid=777888&id=100064', ['facebook.com/100064/posts/777888'], 'facebook.com/100064/posts/777889'],
            'facebook profile' => ['https://www.facebook.com/profile.php?id=100064', ['facebook.com/100064', 'fb.com/100064'], 'facebook.com/profile.php?id=100065'],
            'facebook profile by number' => ['https://www.facebook.com/100064', ['facebook.com/profile.php?id=100064'], 'facebook.com/profile.php?id=100065'],
            'instagram' => ['https://www.instagram.com/p/CxYz12', ['instagr.am/p/CxYz12', 'instagram.com/reel/CxYz12', 'instagram.com/ipob/p/CxYz12'], 'instagram.com/p/CxYz13'],
            'tiktok' => ['https://www.tiktok.com/@ipob/video/7300000000001', ['tiktok.com/@someone/video/7300000000001', 'm.tiktok.com/v/7300000000001.html'], 'tiktok.com/@ipob/video/7300000000002'],
            // Fourth review, R3-MISSING-SPELLINGS.
            'facebook photo' => ['https://www.facebook.com/photo.php?fbid=4455667788', ['facebook.com/photo/?fbid=4455667788', 'facebook.com/photo?fbid=4455667788'], 'facebook.com/photo.php?fbid=4455667789'],
            'twitter statuses' => ['https://twitter.com/ipobusa/status/1730000000000000001', ['twitter.com/statuses/1730000000000000001'], 'twitter.com/statuses/1730000000000000002'],
            'tiktok embed' => ['https://www.tiktok.com/@ipob/video/7300000000001', ['tiktok.com/embed/v2/7300000000001', 'tiktok.com/embed/7300000000001'], 'tiktok.com/embed/v2/7300000000002'],
            'youtube attribution link' => ['https://www.youtube.com/watch?v=AbC123xyz', ['youtube.com/attribution_link?u=%2Fwatch%3Fv%3DAbC123xyz%26feature%3Dshare'], 'youtube.com/attribution_link?u=%2Fwatch%3Fv%3DOther999'],
            'facebook group post' => ['https://www.facebook.com/groups/biafraland/permalink/3344556677', ['facebook.com/groups/biafraland/posts/3344556677'], 'facebook.com/groups/biafraland/posts/3344556678'],
            'facebook reel' => ['https://www.facebook.com/ipob/videos/987654321', ['facebook.com/reel/987654321'], 'facebook.com/reel/987654322'],
        ];
    }

    /** @param  list<string>  $spellings */
    #[DataProvider('platformSpellings')]
    public function test_other_platform_spellings_of_one_page_are_that_page_on_every_surface(string $unlinked, array $spellings, string $other): void
    {
        // B2: pagesOf() did not know these spellings, so every surface missed them.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting($unlinked, 'spelling-'.md5($unlinked));
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        foreach ($spellings as $written) {
            $url = str_starts_with($written, 'https://') ? $written : 'https://'.$written;
            $this->assertNotEmpty(array_intersect(ReaderText::pagesOf($unlinked), ReaderText::pagesOf($url)), $written);
            $this->assertNotNull($reader->named('See '.$written.' now.'), $written);
            $this->assertFalse($reader->mayLink($url), $written);
            $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($url, 'Me'), $written);
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Report', 'url' => $url, 'publisher' => 'Daily Report', 'source_type' => 'media'])
                ->assertSessionHasErrors('url');
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement', 'publisher' => 'IPOB',
                'source_type' => 'movement_statement', 'public_url' => $url])->assertSessionHasErrors('public_url');
        }
        // Another page of the same platform may be named.
        $this->assertNull($reader->named('See '.$other.' now.'));
        $this->assertTrue($reader->mayLink('https://'.$other));
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem('https://'.$other, 'Me'));
    }

    public function test_a_profile_links_name_never_names_an_unlinked_page(): void
    {
        // B3: a link's name was compared only with movement websites; F5: its error was put on the address.
        $this->story();
        $this->storyCiting('https://twitter.com/ipobusa/status/1730000000000000001', 'name-check');
        $writer = $this->staff(Role::Author);
        $save = fn (string $label) => $this->signIn($writer)->put(route('admin.account.update'), ['name' => $writer->name, 'links' => [['label' => 'Site', 'url' => 'https://punchng.com/columns/me'], ['label' => $label, 'url' => 'https://punchng.com/columns/me/all']]]);
        $save('facebook.com/ipob/posts/2')
            ->assertSessionHasErrors(['links.1.label' => 'This name is shown to readers on your profile, but it names the address of a source readers see unlinked on one of our stories (facebook.com/ipob/posts/2). Leave the address out of the name.'])
            ->assertSessionDoesntHaveErrors('links.1.url');
        $save('x.com/ipobusa/status/1730000000000000001')->assertSessionHasErrors('links.1.label');
        $save('My columns')->assertSessionHasNoErrors();

        $writer->forceFill(['profile_links' => [['label' => 'Columns', 'url' => 'https://punchng.com/columns/me'], ['label' => 'see fb.com/ipob/posts/2', 'url' => 'https://punchng.com/columns/me/all']]])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'name-check-story']);
        app(ContentCache::class)->bump();
        $page = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="https://punchng.com/columns/me"', $page);
        $this->assertStringNotContainsString('fb.com/ipob', $page);
        $this->assertStringNotContainsString('columns/me/all', $page);
    }

    public function test_a_profile_link_is_checked_against_every_story_however_many_cite_the_website(): void
    {
        // B4: only 500 stories citing the website were read, in no set order.
        $first = $this->published($this->staff(), $this->category('politics'), ['slug' => 'bulk-0']);
        $row = \Illuminate\Support\Arr::except($first->getAttributes(), ['id']);
        foreach (array_chunk(range(1, 520), 100) as $chunk) {
            \Illuminate\Support\Facades\DB::table('articles')->insert(array_map(fn (int $i) => ['slug' => 'bulk-'.$i, 'title' => 'Bulk '.$i] + $row, $chunk));
        }
        $ids = Article::query()->orderBy('id')->pluck('id')->all();
        $now = now();
        foreach (array_chunk($ids, 100) as $chunk) {
            \Illuminate\Support\Facades\DB::table('article_sources')->insert(array_map(fn (int $id) => ['article_id' => $id, 'title' => 'Report', 'url' => 'https://www.facebook.com/channelstv/posts/'.(1000 + $id),
                'publisher' => 'Channels TV', 'source_type' => 'media', 'position' => 1, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        $this->storyCiting('https://www.facebook.com/ipob/posts/2', 'newest-story');
        $problem = \App\Services\Newsroom\ProfileLinks::problem('https://www.facebook.com/ipob/posts/2', 'Me');
        $this->assertNotNull($problem);
        $this->assertSame(['field' => 'url', 'why' => 'it is the address of a source readers see unlinked on one of our stories (facebook.com/ipob/posts/2)'], $problem);
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem('https://www.facebook.com/channelstv/posts/1005', 'Me'));
    }

    public function test_the_author_page_and_a_profile_save_read_the_sources_once(): void
    {
        // F2: every shared-host link read the sources of up to 500 stories (770 ms for an author page).
        $this->story();
        for ($i = 1; $i <= 30; $i++) {
            $this->storyCiting('https://www.facebook.com/movement'.$i.'/posts/'.(5000 + $i), 'cited-'.$i);
        }
        $writer = $this->staff(Role::Author);
        $links = [['label' => 'Columns', 'url' => 'https://punchng.com/columns/me']];
        foreach (['https://www.facebook.com/writer/posts/9', 'https://x.com/writer', 'https://www.youtube.com/@writer', 'https://t.me/writer/4'] as $url) {
            $links[] = ['label' => 'Me', 'url' => $url];
        }
        $writer->forceFill(['profile_links' => $links])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'writers-own-story']);
        $read = function (callable $request): int {
            $queries = 0;
            \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries): void {
                $queries += str_contains($query->sql, 'article_sources') ? 1 : 0;
            });
            $request();
            \Illuminate\Support\Facades\DB::getEventDispatcher()?->forget(\Illuminate\Database\Events\QueryExecuted::class);

            return $queries;
        };
        $show = function () use ($writer): void {
            app(ContentCache::class)->bump();
            $page = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
            $this->assertStringContainsString('href="https://t.me/writer/4"', $page);
        };
        $show(); // the set is worked out once
        $this->assertLessThanOrEqual(1, $read($show));
        $this->assertLessThanOrEqual(1, $read(fn () => $this->signIn($writer)->put(route('admin.account.update'), ['name' => $writer->name, 'links' => array_slice($links, 0, 2)])->assertSessionHasNoErrors()));
    }

    public function test_a_mobile_address_of_any_website_is_the_same_page(): void
    {
        // N1: since R4, m. was read as the website only on a few social websites, so m.punchng.com/x was linked.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://punchng.com/ipob-statement', 'mobile-any-site');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Mobile copy', 'url' => 'https://m.punchng.com/ipob-statement', 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        $article->sourceRecords()->create(['title' => 'Mobile copy', 'url' => 'https://m.punchng.com/ipob-statement', 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 2]);
        $page = $this->page($article);
        $this->assertStringContainsString('Daily Report (Media report): “Mobile copy” (not linked)', $page);
        $this->assertStringNotContainsString('m.punchng.com', $page);
        // A blogging platform's "mobile" is still a blog of its own (R4).
        $this->assertSame(['mobile.substack.com/p/x'], ReaderText::pagesOf('https://mobile.substack.com/p/x'));
    }

    public function test_a_kind_of_page_with_nothing_that_picks_one_is_no_ones_page(): void
    {
        // F4: a source at facebook.com/watch/?ref=saved unlinked every facebook.com/watch link and mention.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://www.facebook.com/watch/?ref=saved', 'watch-feed');
        $this->assertSame([], ReaderText::pagesOf('https://www.facebook.com/watch/?ref=saved'));
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Channels TV streamed it at facebook.com/watch/?v=555 (see facebook.com/watch).'])
            ->assertSessionHasNoErrors();
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Stream', 'url' => 'https://www.facebook.com/watch/?v=555', 'publisher' => 'Channels TV', 'source_type' => 'media'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_page_and_the_source_form_check_each_source_once(): void
    {
        // F3: the full page checked each source 4 times, and the source form compared every source with every other.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        for ($i = 2; $i <= 60; $i++) {
            $article->sourceRecords()->create(['title' => 'Report '.$i, 'url' => 'https://punchng.com/report-'.$i, 'publisher' => 'Punch', 'source_type' => 'media', 'position' => $i]);
        }
        \App\Models\ArticleSource::$ownChecks = 0;
        $this->page($article);
        $this->assertLessThanOrEqual(60, \App\Models\ArticleSource::$ownChecks);
        \App\Models\ArticleSource::$ownChecks = 0;
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Report 61', 'url' => 'https://punchng.com/report-61', 'publisher' => 'Punch', 'source_type' => 'media'])
            ->assertSessionHasNoErrors();
        $this->assertLessThanOrEqual(2 * 61, \App\Models\ArticleSource::$ownChecks);
    }

    public function test_the_site_list_counts_a_source_by_the_story_pages_own_rule(): void
    {
        // C1: stories were picked with url LIKE '%ipob%', so an address naming ipob.org in another spelling was missed.
        foreach (['https://punchng.com/news/story-x?via=%69pob.org', 'https://punchng.com/news/story-y?via=%EF%BD%89%EF%BD%90%EF%BD%8F%EF%BD%82.org'] as $i => $url) {
            $article = $this->published($this->staff(), $this->category('politics'), ['slug' => 'encoded-'.$i]);
            $source = $article->sourceRecords()->create(['title' => 'Report', 'url' => $url, 'publisher' => 'Punch', 'source_type' => 'media', 'position' => 1]);
            $this->assertTrue($source->unlinkedOnItsOwn([]), $url);
            $this->assertArrayHasKey(ReaderText::pagesOf($url)[0], \App\Services\Newsroom\SiteUnlinkedPages::get()['pages'], $url);
            $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($url, 'Me'), $url);
        }
    }

    public function test_a_general_page_of_an_independent_website_keeps_its_path(): void
    {
        // R3-F4-REGRESSION: "no one's page" applied to every website, so channelstv.com/live/ had no page forms.
        $owner = $this->staff(Role::Owner);
        foreach (['https://www.channelstv.com/live/', 'https://www.channelstv.com/home', 'https://www.channelstv.com/index.php'] as $i => $url) {
            $article = $this->storyCiting($url, 'general-page-'.$i);
            $written = (string) preg_replace('#^https://www\.#', '', $url);
            $this->assertNotSame([], ReaderText::pagesOf($url), $url);
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Read at '.$written.' today.'])->assertSessionHasErrors('note');
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Copy', 'url' => $url, 'publisher' => 'Daily Report', 'source_type' => 'media'])->assertSessionHasErrors('url');
        }
        // On a shared platform such a page is still no one's page (F4).
        $this->assertSame([], ReaderText::pagesOf('https://www.facebook.com/watch/?ref=saved'));
    }

    /** @return list<string> the keys the site list holds in the test cache */
    private function siteListKeys(): array
    {
        $store = \Illuminate\Support\Facades\Cache::getStore();
        $this->assertInstanceOf(\Illuminate\Cache\ArrayStore::class, $store);
        $storage = (new \ReflectionProperty($store, 'storage'))->getValue($store);

        return array_values(array_filter(array_keys($storage), fn (string $key) => str_contains($key, 'mv10:site-unlinked') && ! str_contains($key, ':changes') && ! str_contains($key, ':lock')));
    }

    public function test_the_site_list_is_kept_once_and_worked_out_again_only_for_changed_stories(): void
    {
        // C2: each new state was kept under a new key for a day; C3: every change worked every story out again.
        $stories = [];
        for ($i = 1; $i <= 5; $i++) {
            $stories[] = $this->storyCiting('https://www.facebook.com/movement'.$i.'/posts/'.(7000 + $i), 'kept-'.$i);
        }
        $site = \App\Services\Newsroom\SiteUnlinkedPages::get();
        $this->assertArrayHasKey('facebook.com/movement3/posts/7003', $site['pages']);
        $stories[2]->sourceRecords()->create(['title' => 'Report', 'url' => 'https://punchng.com/x', 'publisher' => 'Punch', 'source_type' => 'media', 'position' => 2]);
        $stories[4]->sourceRecords()->create(['title' => 'Statement 2', 'url' => 'https://www.facebook.com/movement5/posts/8005', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $site = \App\Services\Newsroom\SiteUnlinkedPages::get();
        $this->assertArrayHasKey('facebook.com/movement5/posts/8005', $site['pages']);
        $this->assertSame(2, \App\Services\Newsroom\SiteUnlinkedPages::$storiesWorkedOut);
        $this->assertCount(1, $this->siteListKeys());
    }

    public function test_a_site_list_from_other_rules_is_never_used(): void
    {
        // C4: the key had no rules version, so after a release that changes the rules the old list was used for a day.
        $this->story();
        $real = \App\Services\Newsroom\SiteUnlinkedPages::get();
        $state = (new \ReflectionMethod(\App\Services\Newsroom\SiteUnlinkedPages::class, 'state'))->invoke(null);
        \Illuminate\Support\Facades\Cache::forever('mv10:site-unlinked', ['rules' => \App\Services\Newsroom\SiteUnlinkedPages::RULES_VERSION - 1, 'state' => $state,
            'stories' => [], 'domains' => [], 'pages' => []]);
        (new \ReflectionProperty(\App\Services\Newsroom\SiteUnlinkedPages::class, 'known'))->setValue(null, null);
        $this->assertSame($real['pages'], \App\Services\Newsroom\SiteUnlinkedPages::get()['pages']);
        $this->assertArrayHasKey('facebook.com/ipob/posts/2', $real['pages']);
    }

    public function test_a_page_under_an_unlinked_account_is_found_under_any_of_its_names(): void
    {
        // R3-ALIAS-ACCOUNT: alias spellings were found only for an exact page, not for a page under an unlinked account.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://twitter.com/ipobusa', 'alias-account', 'fact-check');
        foreach (['https://www.facebook.com/ipob', 'https://t.me/ipobchannel', 'https://www.instagram.com/ipob'] as $i => $url) {
            $article->sourceRecords()->create(['title' => 'Account '.$i, 'url' => $url, 'publisher' => 'IPOB', 'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2 + $i]);
        }
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        foreach (['x.com/ipobusa/status/555', 'mobile.twitter.com/ipobusa/status/555', 'fb.com/ipob/posts/999', 'mbasic.facebook.com/ipob/posts/999', 'telegram.me/ipobchannel/55',
            't.me/s/ipobchannel', 'instagr.am/ipob/p/Xyz'] as $written) {
            $this->assertNotNull($reader->named('See '.$written.' now.'), $written);
            $this->assertFalse($reader->mayLink('https://'.$written), $written);
        }
        $this->assertNull($reader->named('See x.com/ipobnews/status/555 and fb.com/ipobnews now.'));
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'He posted x.com/ipobusa/status/1730000000000000009.'])
            ->assertSessionHasErrors('note');
        $verdict = ['claim' => 'Members were arrested', 'claimant' => 'IPOB', 'rating' => 'false', 'rating_explanation' => 'No records.'];
        $this->signIn($owner)->put(route('admin.factcheck.save', $article), $verdict + ['claim_url' => 'https://x.com/ipobusa/status/1730000000000000009'])->assertSessionHasErrors('claim_url');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Post', 'url' => 'https://x.com/ipobusa/status/555', 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        // Stored before: never drawn as a link, nor in the ClaimReview data.
        FactCheck::query()->create(['article_id' => $article->id, 'claim' => 'Members were arrested', 'claimant' => 'IPOB', 'rating' => 'false', 'rating_explanation' => 'No records.',
            'claim_url' => 'https://x.com/ipobusa/status/1730000000000000009', 'checked_by' => $owner->id, 'checked_at' => now()]);
        $page = $this->page($article);
        $this->assertStringNotContainsString('x.com/ipobusa', $page);
        $this->assertStringNotContainsString('x.com\/ipobusa', $page);

        $live = $this->storyCiting('https://www.facebook.com/ipob', 'alias-account-live', 'live');
        $this->signIn($owner)->post(route('admin.live.store', $live), ['body' => 'He posted [this](https://fb.com/ipob/posts/123456789).'])->assertSessionHasErrors('body');
        LiveUpdate::query()->create(['article_id' => $live->id, 'user_id' => $owner->id, 'body' => 'He posted [this](https://fb.com/ipob/posts/123456789).', 'posted_at' => now()]);
        $this->assertStringNotContainsString('fb.com/ipob', $this->page($live));
    }

    public function test_a_profile_link_and_its_name_are_read_like_text(): void
    {
        // R3-PROFILE-WEAKER: profile links were looked up exactly, with no page under an account and no defanged dots.
        $this->storyCiting('https://www.facebook.com/ipob/posts/123456', 'profile-like-text');
        $this->storyCiting('https://twitter.com/ipobusa', 'profile-like-text-2');
        $writer = $this->staff(Role::Author);
        $save = fn (string $url, string $label = 'Me') => $this->signIn($writer)->put(route('admin.account.update'), ['name' => $writer->name, 'links' => [['label' => 'Site', 'url' => 'https://punchng.com/columns/me'], ['label' => $label, 'url' => $url]]]);
        foreach (['https://twitter.com/ipobusa/status/555', 'https://www.facebook.com/ipob/posts/123456/comments', 'https://x.com/ipobusa'] as $url) {
            $save($url)->assertSessionHasErrors('links.1.url');
        }
        foreach (['facebook[.]com/ipob/posts/123456', 'facebook . com/ipob/posts/123456', 'twitter.com/ipobusa/status/555', 'fb(dot)com/ipob/posts/123456'] as $label) {
            $save('https://punchng.com/columns/me/all', $label)->assertSessionHasErrors('links.1.label');
        }
        $save('https://twitter.com/ipobnews', 'Not the same account')->assertSessionHasNoErrors();

        $writer->forceFill(['profile_links' => [['label' => 'Columns', 'url' => 'https://punchng.com/columns/me'], ['label' => 'Post', 'url' => 'https://twitter.com/ipobusa/status/555'],
            ['label' => 'facebook[.]com/ipob/posts/123456', 'url' => 'https://punchng.com/columns/me/all']]])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'profile-like-text-story']);
        app(ContentCache::class)->bump();
        $page = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="https://punchng.com/columns/me"', $page);
        foreach (['ipobusa', 'facebook[.]com', 'columns/me/all'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $page);
        }
    }

    public function test_defanged_full_width_and_backslashed_spellings_of_another_name_are_read(): void
    {
        // R3-OBFUSCATED-ALIAS and R3-BACKSLASH.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://www.facebook.com/ipob/posts/123456', 'defanged-alias');
        foreach (['fb[.]com/ipob/posts/123456', 'fb . com/ipob/posts/123456', "fb\u{3002}com/ipob/posts/123456", "\u{FF46}\u{FF42}.com/ipob/posts/123456",
            'https://www.facebook.com\\ipob\\posts\\123456'] as $written) {
            $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])
                ->assertSessionHasErrors('note');
        }
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'IPOB. Fb.com is not involved.'])->assertSessionHasNoErrors();
    }

    public function test_a_post_number_shared_with_an_unlinked_post_names_the_real_page(): void
    {
        // R3-STORY-FBID-OVERBLOCK: kept (post numbers are site-wide), but the error names the page staff can recognise.
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'See facebook.com/channelstv/posts/2.'])
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (facebook.com/ipob/posts/2). Leave the address out.']);
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string}> */
    public static function unlinkedAccountsUnderAnotherName(): array
    {
        return [
            'telegram preview' => ['https://t.me/s/ipobchannel', ['t.me/ipobchannel', 't.me/ipobchannel/55', 'telegram.me/ipobchannel', 't.me/s/ipobchannel/55'], 't.me/ipobchannelx'],
            'x.com account' => ['https://x.com/ipobusa', ['twitter.com/ipobusa', 'twitter.com/ipobusa/status/555', 'mobile.twitter.com/ipobusa'], 'twitter.com/ipobnews'],
            'fb.com page' => ['https://fb.com/ipob', ['facebook.com/ipob', 'facebook.com/ipob/posts/999', 'm.facebook.com/ipob'], 'facebook.com/ipobnews'],
            'instagr.am account' => ['https://instagr.am/ipob', ['instagram.com/ipob', 'instagram.com/ipob/p/Xyz'], 'instagram.com/ipobnews'],
            'mobile twitter account' => ['https://mobile.twitter.com/ipobusa', ['x.com/ipobusa/status/555', 'twitter.com/ipobusa'], 'x.com/ipobnews'],
        ];
    }

    /** @param  list<string>  $spellings */
    #[DataProvider('unlinkedAccountsUnderAnotherName')]
    public function test_an_unlinked_source_written_under_another_name_is_found_under_its_main_name(string $unlinked, array $spellings, string $other): void
    {
        // Fifth review (independent): the unlinked source's own address was not written in its one form, so an unlinked
        // "t.me/s/ipobchannel" missed "t.me/ipobchannel/55" on every surface.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting($unlinked, 'other-name-'.md5($unlinked));
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        foreach ($spellings as $written) {
            $url = 'https://'.$written;
            $this->assertNotNull($reader->named('See '.$written.' now.'), $written);
            $this->assertFalse($reader->mayLink($url), $written);
            $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($url, 'Me'), $written);
            $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem('https://punchng.com/columns/me', $written), $written);
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Report', 'url' => $url, 'publisher' => 'Daily Report', 'source_type' => 'media'])
                ->assertSessionHasErrors('url');
            $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement', 'publisher' => 'IPOB',
                'source_type' => 'movement_statement', 'public_url' => $url])->assertSessionHasErrors('public_url');
        }
        $this->assertNull($reader->named('See '.$other.' now.'));
        $this->assertTrue($reader->mayLink('https://'.$other));
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem('https://'.$other, 'Me'));
    }

    public function test_a_source_unlinked_because_it_is_under_an_unlinked_account_keeps_its_other_spellings_unlinked(): void
    {
        // Sixth review (independent): a report at a post of an unlinked account is shown unlinked, but only sources unlinked
        // on their own were kept, so the post's other spelling "x.com/i/status/ID" (which names no account) stayed linkable.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://twitter.com/ipobusa', 'descendant-source');
        $tweet = $article->sourceRecords()->create(['title' => 'Post', 'url' => 'https://twitter.com/ipobusa/status/1730000000000000001', 'publisher' => 'Daily Report',
            'source_type' => 'media', 'position' => 2]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $tweet->id)->isShownUnlinked($sources));
        $alias = 'https://x.com/i/status/1730000000000000001';

        // A third source at the other spelling is shown unlinked, as text and links already were.
        $third = $article->sourceRecords()->create(['title' => 'Copy', 'url' => $alias, 'publisher' => 'Other Daily', 'source_type' => 'media', 'position' => 3]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $third->id)->isShownUnlinked($sources));
        $this->assertFalse(ReaderText::forSources($sources)->mayLink($alias));
        $page = $this->page($article);
        $this->assertStringNotContainsString('x.com/i/status', $page);
        $third->delete();
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Copy', 'url' => $alias, 'publisher' => 'Other Daily', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement-2', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'public_url' => $alias])->assertSessionHasErrors('public_url');

        // A profile link and its name, checked against the site list.
        $this->assertArrayHasKey('twitter.com/i/status/1730000000000000001', \App\Services\Newsroom\SiteUnlinkedPages::get()['pages']);
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($alias, 'Me'));
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem('https://punchng.com/columns/me', 'x.com/i/status/1730000000000000001'));
        $writer = $this->staff(Role::Author);
        $writer->forceFill(['profile_links' => [['label' => 'Columns', 'url' => 'https://punchng.com/columns/me'], ['label' => 'Post', 'url' => $alias]]])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'descendant-source-writer']);
        app(ContentCache::class)->bump();
        $author = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="https://punchng.com/columns/me"', $author);
        $this->assertStringNotContainsString('1730000000000000001', $author);
        $this->signIn($writer)->put(route('admin.account.update'), ['name' => $writer->name, 'links' => [['label' => 'Post', 'url' => $alias]]])->assertSessionHasErrors('links.0.url');

        // An independent post with another number stays linkable.
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem('https://x.com/i/status/1730000000000000002', 'Me'));
        $this->assertTrue(ReaderText::forSources($article->sourceRecords()->get())->mayLink('https://x.com/i/status/1730000000000000002'));
    }

    /** @return array<string, array{0: string}> */
    public static function redirectsToTheUnlinkedPost(): array
    {
        return [
            'google' => ['https://www.google.com/url?q=https://www.facebook.com/ipob/posts/2&sa=D'],
            'facebook' => ['https://l.facebook.com/l.php?u=https%3A%2F%2Fwww.facebook.com%2Fipob%2Fposts%2F2&h=AT0abc'],
            'youtube' => ['https://www.youtube.com/redirect?q=https%3A%2F%2Fm.facebook.com%2Fipob%2Fposts%2F2&v=abc'],
            'nested twice' => ['https://www.google.com/url?q='.rawurlencode('https://l.facebook.com/l.php?u='.rawurlencode('https://fb.com/ipob/posts/2'))],
        ];
    }

    #[DataProvider('redirectsToTheUnlinkedPost')]
    public function test_a_redirect_to_an_unlinked_page_is_that_page_on_every_surface(string $redirect): void
    {
        // Seventh review, F1 and F2: only the outer address of a link was read, so a redirect carrying the unlinked post
        // was saved as a profile link and as a second source, and drawn as a link.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('news', 'redirect-'.md5($redirect));
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($redirect, 'Me'));
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem('https://punchng.com/columns/me', (string) preg_replace('#^https://(www\.)?#', '', $redirect)));
        $this->assertFalse(ReaderText::forSources($article->sourceRecords()->get())->mayLink($redirect));
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Copy', 'url' => $redirect, 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$redirect.' today.'])->assertSessionHasErrors('note');
        // Stored before: drawn as plain text, never as a link.
        $copy = $article->sourceRecords()->create(['title' => 'Copy', 'url' => $redirect, 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 2]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $copy->id)->isShownUnlinked($sources));
        $this->assertStringNotContainsString(htmlspecialchars($redirect), $this->page($article));
    }

    public function test_a_redirect_profile_link_is_never_drawn_and_an_independent_redirect_stays(): void
    {
        $this->story('news', 'redirect-profile');
        $writer = $this->staff(Role::Author);
        $writer->forceFill(['profile_links' => [['label' => 'Columns', 'url' => 'https://punchng.com/columns/me'],
            ['label' => 'Post', 'url' => 'https://www.google.com/url?q=https://www.facebook.com/ipob/posts/2&sa=D']]])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'redirect-profile-story']);
        app(ContentCache::class)->bump();
        $author = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="https://punchng.com/columns/me"', $author);
        $this->assertStringNotContainsString('ipob/posts/2', $author);
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem('https://www.google.com/url?q=https://punchng.com/news/x&sa=D', 'Me'));
    }

    public function test_a_youtube_redirect_to_an_unlinked_video_is_shown_unlinked(): void
    {
        $article = $this->storyCiting('https://www.youtube.com/watch?v=AbCdEf12345', 'youtube-redirect');
        $copy = $article->sourceRecords()->create(['title' => 'Copy', 'url' => 'https://www.youtube.com/redirect?q=https://youtu.be/AbCdEf12345', 'publisher' => 'Daily Report',
            'source_type' => 'media', 'position' => 2]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $copy->id)->isShownUnlinked($sources));
    }

    public function test_telegram_dog_is_telegram(): void
    {
        // Seventh review, F3.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://t.me/s/ipobchannel', 'telegram-dog', 'fact-check');
        $url = 'https://telegram.dog/ipobchannel';
        $this->assertFalse(ReaderText::forSources($article->sourceRecords()->get())->mayLink($url));
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($url, 'Me'));
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Copy', 'url' => $url, 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement-3', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'public_url' => $url.'/55'])->assertSessionHasErrors('public_url');
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'See telegram.dog/ipobchannel/55.'])->assertSessionHasErrors('note');
        $verdict = ['claim' => 'Members were arrested', 'claimant' => 'IPOB', 'rating' => 'false', 'rating_explanation' => 'No records.'];
        $this->signIn($owner)->put(route('admin.factcheck.save', $article), $verdict + ['claim_url' => $url.'/55'])->assertSessionHasErrors('claim_url');
    }

    public function test_a_short_link_is_not_linked_beside_an_unlinked_page_of_its_platform(): void
    {
        // Seventh review, F4: a short link nobody can read could be the unlinked page.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://www.facebook.com/ipob/videos/987654321', 'short-link');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'IPOB statement', 'url' => 'https://ipob.org/statement-4', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'public_url' => 'https://fb.watch/abcDEF/'])->assertSessionHasErrors('public_url');
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Clip', 'url' => 'https://fb.watch/abcDEF/', 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        $clip = $article->sourceRecords()->create(['title' => 'Clip', 'url' => 'https://fb.watch/abcDEF/', 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 2]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $clip->id)->isShownUnlinked($sources));
        $reader = ReaderText::forSources($sources);
        $this->assertFalse($reader->mayLink('https://fb.me/xyz'));
        // A short link of another platform stays linkable. t.co wraps a link to any website, as bit.ly does, so it stays
        // linkable beside an unlinked Twitter page too (eighth review, R7-3, which replaces the seventh's strict rule).
        $this->assertTrue($reader->mayLink('https://t.co/AbC123'));
        $twitter = $this->storyCiting('https://twitter.com/ipobusa', 'short-link-twitter');
        $this->assertTrue(ReaderText::forSources($twitter->sourceRecords()->get())->mayLink('https://t.co/AbC123'));
    }

    /** @return array<string, array{0: string}> */
    public static function obfuscatedPaths(): array
    {
        return [
            'spaced slashes' => ['facebook . com / ipob / posts / 2'],
            'division slash' => ["facebook.com\u{2215}ipob\u{2215}posts\u{2215}2"],
            'fraction slash' => ["facebook.com\u{2044}ipob\u{2044}posts\u{2044}2"],
            'cyrillic a' => ["f\u{0430}cebook.com/ipob/posts/2"],
            'greek omicron' => ["faceb\u{03BF}\u{03BF}k.com/ipob/posts/2"],
        ];
    }

    #[DataProvider('obfuscatedPaths')]
    public function test_spaced_look_alike_slashes_and_letters_are_read(string $written): void
    {
        // Seventh review, F5.
        $owner = $this->staff(Role::Owner);
        $article = $this->story('news', 'obfuscated-'.md5($written));
        $this->assertNotNull(ReaderText::forSources($article->sourceRecords()->get())->named('It is at '.$written.' now.'));
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'It is at '.$written.' now.'])->assertSessionHasErrors('note');
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'Officials in Lagos / Abuja said so.'])->assertSessionHasNoErrors();
    }

    public function test_the_corrections_page_works_out_a_storys_sources_once(): void
    {
        // Seventh review, F6: each correction worked its story's 200 sources out again, reading every source through the
        // model once per source (cold /corrections took 11 seconds with 20 corrections).
        $article = $this->story('news', 'many-sources');
        for ($i = 2; $i <= 200; $i++) {
            $article->sourceRecords()->create(['title' => 'Report '.$i, 'url' => 'https://punchng.com/news/report-'.$i, 'publisher' => 'Punch', 'source_type' => 'media', 'position' => $i]);
        }
        for ($i = 1; $i <= 10; $i++) {
            \App\Models\Correction::query()->create(['article_id' => $article->id, 'user_id' => $article->user_id, 'type' => 'clarification',
                'note' => 'Note '.$i.': see facebook.com/ipob/posts/2.', 'published_at' => now()->subMinutes($i)]);
        }
        app(ContentCache::class)->bump();
        \App\Models\ArticleSource::$listReads = 0;
        $page = (string) $this->get(route('corrections'))->assertOk()->getContent();
        $this->assertStringContainsString('Note 10: see', $page);
        $this->assertStringNotContainsString('facebook.com/ipob/posts/2', $page);
        $this->assertLessThanOrEqual(10 * 200 + 2 * 200, \App\Models\ArticleSource::$listReads);
    }

    public function test_a_page_with_a_dot_in_its_name_is_another_page_in_text_as_in_links(): void
    {
        // Seventh review, F7: an unlinked facebook.com/ipob withheld the text "facebook.com/ipob.usa", while a link there stayed.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://www.facebook.com/ipob', 'dotted-page');
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        $this->assertNull($reader->named('See facebook.com/ipob.usa today.'));
        $this->assertTrue($reader->mayLink('https://facebook.com/ipob.usa'));
        $this->assertNotNull($reader->named('See facebook.com/ipob.'));
        $this->assertNotNull($reader->named('See facebook.com/ipob/posts/5. Then more.'));
        $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => 'See facebook.com/ipob.usa today.'])->assertSessionHasNoErrors();
    }

    /**
     * A candidate address that must be read as the unlinked page on every surface: never a profile link, never a second
     * source, never a link, and shown unlinked when stored before.
     */
    private function assertReadAsTheUnlinkedPage(Article $article, string $candidate): void
    {
        $owner = $this->staff(Role::Owner);
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($candidate, 'Me'), 'profile link '.$candidate);
        $this->assertFalse(ReaderText::forSources($article->sourceRecords()->get())->mayLink($candidate), 'link '.$candidate);
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Copy', 'url' => $candidate, 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasErrors('url');
        $copy = $article->sourceRecords()->create(['title' => 'Copy', 'url' => $candidate, 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 9]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $copy->id)->isShownUnlinked($sources), 'stored '.$candidate);
        $this->assertStringNotContainsString('href="'.htmlspecialchars($candidate), $this->page($article));
        $copy->delete();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function archiveCopiesOfAQueryPage(): array
    {
        $video = 'https://www.youtube.com/watch?v=AbCdEf12345';
        $post = 'https://www.vanguardngr.com/?p=48211';

        return [
            'wayback video' => [$video, 'https://web.archive.org/web/20241201000000/https://www.youtube.com/watch?v=AbCdEf12345'],
            'wayback raw video' => [$video, 'https://web.archive.org/web/20241201000000id_/https://www.youtube.com/watch?v=AbCdEf12345'],
            'archive.ph video' => [$video, 'https://archive.ph/https://www.youtube.com/watch?v=AbCdEf12345'],
            'wayback query page' => [$post, 'https://web.archive.org/web/2024/https://vanguardngr.com/?p=48211'],
            'wayback without scheme' => [$post, 'https://web.archive.org/web/2024/vanguardngr.com/?p=48211'],
            'amp cache' => [$post, 'https://www-vanguardngr-com.cdn.ampproject.org/c/s/www.vanguardngr.com/?p=48211'],
            'google cache' => [$post, 'https://webcache.googleusercontent.com/search?q=cache:https://www.vanguardngr.com/?p=48211'],
        ];
    }

    #[DataProvider('archiveCopiesOfAQueryPage')]
    public function test_an_archive_or_cache_copy_of_a_page_picked_by_its_query_is_that_page(string $unlinked, string $copy): void
    {
        // Eighth review, R7-1 (blocker): the query of an address carried in a path ("/web/2024/https://...watch?v=ID") is
        // the outer address's query, so the carried address lost it and the copy stayed a link.
        $article = $this->storyCiting($unlinked, 'archive-'.md5($copy));
        $this->assertReadAsTheUnlinkedPage($article, $copy);
        // A copy of another page stays linkable.
        $other = str_replace(['AbCdEf12345', '48211'], ['ZyXwVu98765', '48212'], $copy);
        $this->assertTrue(ReaderText::forSources($article->sourceRecords()->get())->mayLink($other), $other);
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem($other, 'Me'));
    }

    /** @return array<string, array{0: string}> */
    public static function unlinkedSourcesThatLeadElsewhere(): array
    {
        return [
            'google redirect' => ['https://www.google.com/url?q=https://www.facebook.com/ipob/posts/2&sa=D'],
            'wayback copy' => ['https://web.archive.org/web/20241201000000/https://www.facebook.com/ipob/posts/2'],
            'archive.ph copy' => ['https://archive.ph/https://m.facebook.com/ipob/posts/2'],
        ];
    }

    #[DataProvider('unlinkedSourcesThatLeadElsewhere')]
    public function test_the_page_an_unlinked_redirect_or_archive_copy_leads_to_is_kept_unlinked(string $unlinked): void
    {
        // Eighth review, R7-2 (blocker): only the candidate was read through its redirects and copies, not the unlinked
        // source, so the post a movement's statement at a redirect leads to stayed linkable everywhere.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting($unlinked, 'leads-elsewhere-'.md5($unlinked));
        $media = $article->sourceRecords()->create(['title' => 'Post', 'url' => 'https://www.facebook.com/ipob/posts/2', 'publisher' => 'Daily Report',
            'source_type' => 'media', 'position' => 2]);
        $sources = $article->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $media->id)->isShownUnlinked($sources));
        $media->delete();
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        $this->assertNotNull($reader->named('See facebook.com/ipob/posts/2 for it.'));
        $this->assertFalse($reader->mayLink('https://www.facebook.com/ipob/posts/2'));
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem('https://www.facebook.com/ipob/posts/2', 'Me'));
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Copy', 'url' => 'https://m.facebook.com/ipob/posts/2', 'publisher' => 'Daily Report',
            'source_type' => 'media'])->assertSessionHasErrors('url');
        // Another post of the page stays linkable.
        $this->assertTrue($reader->mayLink('https://www.facebook.com/ipob/posts/3'));
    }

    public function test_wrappers_nested_any_number_of_times_are_read_to_the_end(): void
    {
        // Eighth review, R7-4: four nested Google wrappers passed every surface (the chain stopped at three).
        $article = $this->story('news', 'nested-four');
        $wrap = function (string $address, int $times): string {
            for ($i = 0; $i < $times; $i++) {
                $address = 'https://www.google.com/url?q='.rawurlencode($address).'&sa=D';
            }

            return $address;
        };
        $this->assertReadAsTheUnlinkedPage($article, $wrap('https://www.facebook.com/ipob/posts/2', 4));
        // As the unlinked source too.
        $other = $this->storyCiting($wrap('https://www.facebook.com/ipob/posts/7', 4), 'nested-four-unlinked');
        $this->assertFalse(ReaderText::forSources($other->sourceRecords()->get())->mayLink('https://www.facebook.com/ipob/posts/7'));
        // More addresses than can be read: never linked.
        $deep = 'https://punchng.com/x';
        for ($i = 0; $i < 20; $i++) {
            $deep = 'https://www.google.com/url?q='.rawurlencode($deep);
        }
        $this->assertFalse(ReaderText::forSources($article->sourceRecords()->get())->mayLink($deep));
        $this->assertTrue(ReaderText::forSources($article->sourceRecords()->get())->mayLink('https://www.google.com/url?q='.rawurlencode('https://www.google.com/url?q='.rawurlencode('https://punchng.com/x'))));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function encodedHosts(): array
    {
        return [
            'encoded first letter' => ['https://m.facebook.com/ipob/posts/2', 'https://%66acebook.com/ipob/posts/2'],
            'encoded inner letter' => ['https://m.facebook.com/ipob/posts/2', 'https://www.f%61cebook.com/ipob/posts/2'],
            'encoded youtube' => ['https://www.youtube.com/watch?v=AbCdEf12345', 'https://%79outube.com/watch?v=AbCdEf12345'],
            'upper case' => ['https://m.facebook.com/ipob/posts/2', 'https://WWW.FACEBOOK.COM/ipob/posts/2'],
            'punycode' => ['https://bücher-ipob.de/statement', 'https://xn--bcher-ipob-9db.de/statement'],
            'unicode for punycode' => ['https://xn--bcher-ipob-9db.de/statement', 'https://bücher-ipob.de/statement'],
        ];
    }

    #[DataProvider('encodedHosts')]
    public function test_a_percent_encoded_or_international_host_is_read_as_a_browser_reads_it(string $unlinked, string $candidate): void
    {
        // Eighth review, R7-5: "%66acebook.com" was not facebook.com, so rows the importer or the newsroom wrote that way
        // were not shown unlinked, and a candidate written that way passed.
        $article = $this->storyCiting($unlinked, 'encoded-host-'.md5($unlinked.$candidate));
        $this->assertReadAsTheUnlinkedPage($article, $candidate);
        // As the unlinked source written that way.
        $reverse = $this->storyCiting($candidate, 'encoded-host-reverse-'.md5($unlinked.$candidate));
        $plain = $reverse->sourceRecords()->create(['title' => 'Copy', 'url' => $unlinked, 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 2]);
        $sources = $reverse->sourceRecords()->get();
        $this->assertTrue($sources->firstWhere('id', $plain->id)->isShownUnlinked($sources));
    }

    public function test_general_short_links_are_profile_links_and_sources_again(): void
    {
        // Eighth review, R7-3 (regression against main): every link on a general shortener was refused beside any
        // unlinked page, and the site always has one, so staff profile links on linktr.ee or bit.ly were dropped.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting('https://www.facebook.com/ipob/videos/987654321', 'general-short-links');
        $this->storyCiting('https://twitter.com/ipobusa', 'general-short-links-twitter');
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        $general = ['https://linktr.ee/writer', 'https://lnkd.in/abc123', 'https://bit.ly/3xYz', 'https://wp.me/p1-2', 'https://amzn.to/4abc', 'https://t.co/AbC123',
            'https://l.facebook.com/l.php?u=https%3A%2F%2Fpunchng.com%2Fx'];
        foreach ($general as $link) {
            $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem($link, 'Me'), $link);
            $this->assertTrue($reader->mayLink($link), $link);
        }
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Report', 'url' => 'https://bit.ly/3xYz', 'publisher' => 'Daily Report', 'source_type' => 'media'])
            ->assertSessionHasNoErrors();
        $writer = $this->staff(Role::Author);
        $writer->forceFill(['profile_links' => [['label' => 'All my links', 'url' => 'https://linktr.ee/writer'], ['label' => 'LinkedIn', 'url' => 'https://lnkd.in/abc123']]])->save();
        $this->published($writer, $this->category('politics'), ['slug' => 'general-short-links-writer']);
        app(ContentCache::class)->bump();
        $author = (string) $this->get($writer->fresh()->publicUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="https://linktr.ee/writer"', $author);
        $this->assertStringContainsString('href="https://lnkd.in/abc123"', $author);
        // A short link of the platform of an unlinked page is still refused.
        foreach (['https://fb.watch/abcDEF/', 'https://fb.me/xyz'] as $link) {
            $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem($link, 'Me'), $link);
            $this->assertFalse($reader->mayLink($link), $link);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function moreLookAlikes(): array
    {
        return [
            'latin tone six' => ["face\u{0185}ook.com/ipob/posts/2"],
            'small capital o' => ["faceb\u{1D0F}\u{1D0F}k.com/ipob/posts/2"],
            'middle dot' => ["facebook\u{00B7}com/ipob/posts/2"],
            'katakana middle dot' => ["facebook\u{30FB}com/ipob/posts/2"],
            'bullet operator' => ["facebook\u{2219}com/ipob/posts/2"],
            'syriac full stop' => ["facebook\u{0701}com/ipob/posts/2"],
            'movement address with a middle dot' => ["ipob\u{00B7}org"],
        ];
    }

    #[DataProvider('moreLookAlikes')]
    public function test_more_look_alike_letters_and_dots_are_read(string $written): void
    {
        // Eighth review, R7-6.
        $article = $this->story('news', 'look-alike-'.md5($written));
        $this->assertNotNull(ReaderText::forSources($article->sourceRecords()->get())->named('It is at '.$written.' now.'));
    }

    public function test_a_hashbang_address_is_the_page_after_it(): void
    {
        // Eighth review, R7-7: "twitter.com/#!/ipobusa" is the page twitter.com/ipobusa.
        $article = $this->storyCiting('https://twitter.com/ipobusa', 'hashbang');
        $this->assertReadAsTheUnlinkedPage($article, 'https://twitter.com/#!/ipobusa');
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        $this->assertNotNull($reader->named('See twitter.com/#!/ipobusa/status/5 today.'));
        $this->assertFalse(ReaderText::forSources($this->story('news', 'hashbang-facebook')->sourceRecords()->get())->mayLink('https://www.facebook.com/#!/ipob/posts/2'));
        // An unlinked source written that way keeps the page unlinked.
        $old = $this->storyCiting('https://twitter.com/#!/ipobusa', 'hashbang-unlinked');
        $this->assertFalse(ReaderText::forSources($old->sourceRecords()->get())->mayLink('https://twitter.com/ipobusa/status/1'));
        // A fragment that is no hashbang is not a page.
        $this->assertTrue($reader->mayLink('https://twitter.com/#ipobusa'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unlinkedWrappersAndAnOrdinaryOne(): array
    {
        $post = 'https://www.facebook.com/ipob/posts/2';
        $report = 'https://www.reuters.com/world/africa/x';

        return [
            'google' => ['https://www.google.com/url?q='.$post.'&sa=D', 'https://www.google.com/url?q='.$report.'&sa=D'],
            'youtube' => ['https://www.youtube.com/redirect?q='.rawurlencode($post), 'https://www.youtube.com/redirect?q='.rawurlencode($report)],
            'facebook' => ['https://l.facebook.com/l.php?u='.rawurlencode($post).'&h=AT0', 'https://l.facebook.com/l.php?u='.rawurlencode($report).'&h=AT1'],
            'archive' => ['https://web.archive.org/web/20241201000000/'.$post, 'https://web.archive.org/web/20241201000000/'.$report],
        ];
    }

    #[DataProvider('unlinkedWrappersAndAnOrdinaryOne')]
    public function test_an_unlinked_wrapper_keeps_only_what_it_carries_unlinked(string $unlinked, string $ordinary): void
    {
        // Final gate of PR 64, G64-1 (regression against main): an unlinked source at a redirect also put the redirect's own
        // page ("google.com/url") in the unlinked set, so every other redirect of the story, and the page it leads to,
        // were shown unlinked.
        $owner = $this->staff(Role::Owner);
        $article = $this->storyCiting($unlinked, 'wrapper-'.md5($unlinked));
        $wrapped = $article->sourceRecords()->create(['title' => 'Report', 'url' => $ordinary, 'publisher' => 'Reuters', 'source_type' => 'media', 'position' => 2]);
        $direct = $article->sourceRecords()->create(['title' => 'Report', 'url' => 'https://www.reuters.com/world/africa/x', 'publisher' => 'Reuters', 'source_type' => 'media', 'position' => 3]);
        $sources = $article->sourceRecords()->get();
        $this->assertFalse($sources->firstWhere('id', $wrapped->id)->isShownUnlinked($sources));
        $this->assertFalse($sources->firstWhere('id', $direct->id)->isShownUnlinked($sources));
        $reader = ReaderText::forSources($sources);
        $this->assertTrue($reader->mayLink($ordinary));
        $this->assertNull($reader->named('See '.$ordinary.' for it.'));
        $this->assertNull(\App\Services\Newsroom\ProfileLinks::problem($ordinary, 'Me'));
        $this->signIn($owner)->post(route('admin.sources.store', $article), ['title' => 'Other', 'url' => str_replace('/x', '/y', $ordinary), 'publisher' => 'Reuters', 'source_type' => 'media'])
            ->assertSessionHasNoErrors();
        // What it carries stays unlinked.
        $this->assertFalse($reader->mayLink('https://m.facebook.com/ipob/posts/2'));
        $this->assertNotNull(\App\Services\Newsroom\ProfileLinks::problem('https://www.facebook.com/ipob/posts/2', 'Me'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function queryOnlyPages(): array
    {
        return [
            'x search' => ['https://x.com/search?q=%23FreeNnamdiKanu', 'https://x.com/search?q=%23EndSARS'],
            'x search, another order' => ['https://x.com/search?src=typed_query&q=%23FreeNnamdiKanu', 'https://twitter.com/search?src=typed_query&q=%23EndSARS'],
            'youtube results' => ['https://www.youtube.com/results?search_query=biafra+referendum', 'https://www.youtube.com/results?search_query=lagos+traffic'],
            'facebook search' => ['https://www.facebook.com/search/top?q=ipob', 'https://www.facebook.com/search/top?q=endsars'],
            'instagram explore' => ['https://www.instagram.com/explore/search/keyword/?q=biafra', 'https://www.instagram.com/explore/search/keyword/?q=lagos'],
        ];
    }

    #[DataProvider('queryOnlyPages')]
    public function test_a_search_page_keeps_its_query(string $unlinked, string $other): void
    {
        // G64-1, related case: a statement at x.com/search?q=%23FreeNnamdiKanu was kept as "twitter.com/search", which
        // unlinked every other search, a separate #EndSARS source included.
        $article = $this->storyCiting($unlinked, 'search-'.md5($unlinked));
        $source = $article->sourceRecords()->create(['title' => 'Search', 'url' => $other, 'publisher' => 'Daily Report', 'source_type' => 'media', 'position' => 2]);
        $sources = $article->sourceRecords()->get();
        $this->assertFalse($sources->firstWhere('id', $source->id)->isShownUnlinked($sources));
        $reader = ReaderText::forSources($sources);
        $this->assertTrue($reader->mayLink($other));
        $this->assertNull($reader->named('See '.$other.' now.'));
        // The search itself stays unlinked, under any name.
        $this->assertFalse($reader->mayLink(str_replace(['https://x.com', 'https://www.'], ['https://twitter.com', 'https://m.'], $unlinked)));
    }

    public function test_the_scheduler_keeps_the_site_list_worked_out(): void
    {
        // Final gate, G64-3: the first author page after a release (a new RULES_VERSION) worked the whole site list out.
        $this->storyCiting('https://www.facebook.com/ipob/posts/2', 'warm-site-list');
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($event) => (string) $event->command);
        $this->assertTrue($events->contains(fn (string $command) => str_contains($command, 'newsroom:warm-unlinked-pages')));
        $this->artisan('newsroom:warm-unlinked-pages')->assertSuccessful();
        // A new process (nothing remembered in it) reads the stored list without working anything out.
        (new \ReflectionProperty(\App\Services\Newsroom\SiteUnlinkedPages::class, 'known'))->setValue(null, null);
        \App\Services\Newsroom\SiteUnlinkedPages::$storiesWorkedOut = 0;
        $this->assertArrayHasKey('facebook.com/ipob/posts/2', \App\Services\Newsroom\SiteUnlinkedPages::get()['pages']);
        $this->assertSame(0, \App\Services\Newsroom\SiteUnlinkedPages::$storiesWorkedOut);
    }
}
