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
        $this->assertStringContainsString('IPOB posted a statement: [address not shown]', $page);
        $this->assertStringContainsString(ReaderText::WITHHELD_UPDATE, $page);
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

    public function test_a_script_with_only_a_tracking_part_is_no_page_and_a_forum_topic_is_one(): void
    {
        $owner = $this->staff(Role::Owner);
        $article = $this->story();
        $article->sourceRecords()->create(['title' => 'Clip', 'url' => 'https://www.youtube.com/watch?si=share1', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 2]);
        $article->sourceRecords()->create(['title' => 'Forum post', 'url' => 'https://forum.example.org/viewtopic.php?t=123', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => false, 'position' => 3]);
        $store = fn (string $note) => $this->signIn($owner)->post(route('admin.corrections.store', $article), ['type' => 'clarification', 'note' => $note]);

        $store('See youtube.com/watch?v=Other999 and forum.example.org/viewtopic.php?t=999.')->assertSessionHasNoErrors();
        $store('See forum.example.org/viewtopic.php?t=123.')
            ->assertSessionHasErrors(['note' => 'This note is shown to readers, but it names the address of a source of this story that readers see unlinked (forum.example.org/viewtopic.php?t=123). Leave the address out.']);
        // Two blogs on one platform are two websites; only labels such as "m." or "www." in front mean the same website.
        $this->assertSame(['ipob.livejournal.com/2024/news', 'm.ipob.livejournal.com/2024/news'], ReaderText::pagesOf('https://m.ipob.livejournal.com/2024/news'));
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
}
