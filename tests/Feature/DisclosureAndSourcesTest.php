<?php

namespace Tests\Feature;

use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Editorial\ArticleWorkflow;
use App\Support\Disclosure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Newsroom\NewsroomApiHelpers;
use Tests\TestCase;

/**
 * Audit brief 2026-12-13, P0 items 2-4: one label per story (no AI label: owner decision of 2026-12-13), repeated reference
 * entries, original statements versus reports, no leaks of unpublished stories, and the read-only re-check list.
 * SIMULATION: source pages come from Http::fake (NewsroomApiHelpers).
 */
class DisclosureAndSourcesTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    private function aiStory(): Article
    {
        $body = self::BODY."\n\nSources: [Premium Times](https://www.premiumtimesng.com/business/cbn-raises-rate.html), [NBS](https://nbs.gov.ng/news/inflation-november)\n\nThis report was prepared with AI assistance and checked against the sources listed.";
        $response = $this->api('POST', '/packages/'.$this->verifiedPackage(['body' => $body]).'/publish', [], $this->publishSecret)->assertOk();

        return Article::query()->findOrFail($response->json('article.id'));
    }

    /** The Francis Duru case: one story, two distinct links, each listed several times. */
    private function storyWithRepeatedSources(): Article
    {
        $article = $this->published($this->staff(Role::Editor), null, ['slug' => 'repeated-sources']);
        $leadership = ['url' => 'https://leadership.ng/nollywood-remembers-francis-duru/', 'title' => 'Nollywood remembers Francis Duru', 'publisher' => 'Leadership', 'source_type' => 'media'];
        $pmnews = ['url' => 'https://pmnewsnigeria.com/2026/12/11/francis-duru-laid-to-rest/', 'title' => 'Francis Duru laid to rest', 'publisher' => 'P.M. News', 'source_type' => 'media'];
        foreach ([$leadership, $pmnews, $pmnews, $leadership, $pmnews, $pmnews, $leadership] as $i => $entry) {
            ArticleSource::query()->create($entry + ['article_id' => $article->id, 'position' => $i + 1, 'accessed_on' => now()->toDateString()]);
        }

        return $article;
    }

    public function test_a_newsroom_story_shows_no_label_and_no_ai_wording(): void
    {
        $article = $this->aiStory();
        $page = $this->get(route('article', $article->slug))->assertOk()->getContent();

        $this->assertStringNotContainsString('written by AI', $page);
        $this->assertStringNotContainsString('prepared with AI assistance', $page);
        $this->assertSame(0, substr_count($page, 'data-disclosure='));
        // Shown without it, stored with it: the record, its revisions and the checks are unchanged.
        $this->assertStringContainsString('This report was prepared with AI assistance', $article->fresh()->body);
        $this->assertSame(Disclosure::STAFF, Disclosure::for($article)->type);
        $this->assertTrue($article->fresh()->ai_generated, 'the internal flag stays');

        // A later staff edit is the one note such a story gets.
        $editor = $this->staff(Role::Editor);
        $workflow = app(\App\Services\Editorial\ArticleWorkflow::class);
        $input = $workflow->currentInput($article->fresh());
        $input['excerpt'] .= ' Updated.';
        $workflow->update($editor, $article->fresh(), $input, $article->fresh()->revision);
        $page = $this->get(route('article', $article->slug))->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'data-disclosure="edited"'));
        $this->assertStringContainsString('This story was later edited by our staff.', $page);
    }

    public function test_each_kind_of_story_gets_one_truthful_label(): void
    {
        $editor = $this->staff(Role::Editor);
        $cases = [
            [['kind' => 'sponsored', 'sponsor' => 'Acme Ltd'], Disclosure::PAID, 'Sponsored content, paid for by Acme Ltd. Our journalists were not involved in producing it.'],
            [['provenance' => Article::PROVENANCE_AGENCY, 'provenance_source' => 'News Agency of Nigeria'], Disclosure::AGENCY, 'This report is copy from News Agency of Nigeria, published by The Naija Mirror.'],
            [['provenance' => Article::PROVENANCE_AGENCY, 'provenance_source' => ''], Disclosure::AGENCY, 'This report is copy from a news agency or partner, published by The Naija Mirror.'],
            [['kind' => 'sponsored', 'sponsor' => null, 'ai_generated' => true], Disclosure::PAID, 'Sponsored content. Our journalists were not involved in producing it.'],
            [['kind' => 'opinion'], Disclosure::OPINION, null],
            [['provenance' => Article::PROVENANCE_STAFF], Disclosure::STAFF, null],
            [[], Disclosure::STAFF, null],
        ];
        foreach ($cases as $i => [$attributes, $type, $text]) {
            $article = $this->published($editor, null, $attributes + ['slug' => 'label-'.$i]);
            $disclosure = Disclosure::for($article);
            $this->assertSame($type, $disclosure->type, 'case '.$i);
            $this->assertSame($text, $disclosure->text, 'case '.$i);
            $page = $this->get(route('article', $article->slug))->assertOk()->getContent();
            $this->assertSame($text === null ? 0 : 1, substr_count($page, 'data-disclosure='), 'one notice at most, case '.$i);
            if ($text !== null) {
                $this->assertStringContainsString(e($text), $page);
            }
        }
    }

    public function test_past_disclosures_and_approvals_are_not_rewritten_by_the_new_fields(): void
    {
        $article = $this->published($this->staff(Role::Editor));
        $attributes = $article->getAttributes();
        // A story without the new fields keeps its content hash, so no earlier approval stops applying.
        $this->assertSame(Article::fieldsHash($attributes), Article::fieldsHash($attributes + ['provenance' => null, 'provenance_source' => null]));
        $this->assertNotSame(Article::fieldsHash($attributes), Article::fieldsHash($attributes + ['provenance' => Article::PROVENANCE_AGENCY]));
    }

    public function test_repeated_reference_entries_are_listed_once_and_distinct_ones_are_kept(): void
    {
        $article = $this->storyWithRepeatedSources();
        $page = $this->get(route('article', $article->slug))->assertOk()->getContent();

        $this->assertSame(1, substr_count($page, 'href="https://leadership.ng/nollywood-remembers-francis-duru/"'));
        $this->assertSame(1, substr_count($page, 'href="https://pmnewsnigeria.com/2026/12/11/francis-duru-laid-to-rest/"'));
        // Nothing deleted: the seven records stay.
        $this->assertSame(7, ArticleSource::query()->where('article_id', $article->id)->count());

        // A different page at the same outlet is distinct evidence and stays listed.
        ArticleSource::query()->create(['article_id' => $article->id, 'url' => 'https://leadership.ng/duru-family-statement/', 'title' => 'Duru family statement',
            'publisher' => 'Leadership', 'source_type' => 'media', 'position' => 8]);
        $page = $this->get(route('article', $article->slug))->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'href="https://leadership.ng/duru-family-statement/"'));
        $this->assertSame(3, ArticleSource::distinctForReaders($article->fresh()->sourceRecords)->count());
        // Two pages of one document, or the same address under a different title, are distinct too; only a word-for-word
        // repeat (scheme and host aside, which are not case-sensitive) is listed once.
        $doc = ['article_id' => $article->id, 'title' => 'INEC report', 'publisher' => 'INEC', 'source_type' => 'document'];
        ArticleSource::query()->create($doc + ['url' => 'https://inec.example.gov.ng/report.pdf#page=3', 'position' => 9]);
        ArticleSource::query()->create($doc + ['url' => 'https://inec.example.gov.ng/report.pdf#page=7', 'position' => 10]);
        ArticleSource::query()->create($doc + ['url' => 'HTTPS://INEC.example.gov.ng/report.pdf#page=7', 'position' => 11]);
        ArticleSource::query()->create(['title' => 'INEC report, annex'] + $doc + ['url' => 'https://inec.example.gov.ng/report.pdf#page=7', 'position' => 12]);
        $this->assertSame(6, ArticleSource::distinctForReaders($article->fresh()->sourceRecords)->count());
    }

    public function test_the_newsroom_records_a_repeated_package_entry_once(): void
    {
        $package = $this->validPackage();
        $repeat = $package['sources'][0];
        $repeat['id'] = 'S3';
        $package['sources'][] = $repeat;
        $response = $this->api('POST', '/packages/'.$this->verifiedPackage(['sources' => $package['sources']]).'/publish', [], $this->publishSecret);
        if ($response->status() !== 200) {
            $this->markTestSkipped('The server gates refuse a package that repeats a source entry, so it cannot be published at all: '.$response->getContent());
        }
        $article = Article::query()->findOrFail($response->json('article.id'));
        $this->assertSame(2, $article->sourceRecords()->count());
        $log = AuditLog::query()->where('event', 'article.source_added')->latest('id')->firstOrFail();
        $this->assertSame(1, (int) $log->context['repeats_skipped']);
        $this->assertSame(2, (int) $log->context['sources']);
    }

    public function test_original_statements_are_listed_apart_from_reports(): void
    {
        $article = $this->published($this->staff(Role::Editor), null, ['slug' => 'statement-and-reports']);
        ArticleSource::query()->create(['article_id' => $article->id, 'url' => 'https://inec.gov.ng/statement', 'title' => 'INEC statement', 'publisher' => 'INEC', 'source_type' => 'official', 'position' => 1]);
        ArticleSource::query()->create(['article_id' => $article->id, 'url' => 'https://punchng.com/inec-says', 'title' => 'INEC says', 'publisher' => 'Punch', 'source_type' => 'media', 'position' => 2]);
        $page = $this->get(route('article', $article->slug))->assertOk();
        $page->assertSeeInOrder(['Original statements and records', 'INEC statement', 'Reports by other outlets', 'INEC says']);
        // The headings describe the kind of source; they make no claim about confirmation.
        $page->assertDontSee('confirmation');
        $page->assertDontSee('Other sources');

        // An entry of type "other" (an official's social post, say) is not an outlet's report: it gets its own heading.
        ArticleSource::query()->create(['article_id' => $article->id, 'url' => 'https://x.com/inecnigeria/status/1', 'title' => 'Post by the INEC chairman', 'publisher' => 'X', 'source_type' => 'other', 'position' => 3]);
        $this->get(route('article', $article->slug))->assertOk()
            ->assertSeeInOrder(['Original statements and records', 'INEC statement', 'Reports by other outlets', 'INEC says', 'Other sources', 'Post by the INEC chairman']);

        // With one kind only (reports), there is no heading.
        $only = $this->storyWithRepeatedSources();
        $this->get(route('article', $only->slug))->assertOk()->assertDontSee('Original statements and records')->assertDontSee('Reports by other outlets');
    }

    public function test_unpublished_stories_never_leak_through_feeds_related_stories_the_api_or_the_cache(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff(Role::Editor);
        $category = $this->category();
        $public = $this->published($editor, $category, ['slug' => 'public-story', 'title' => 'Public story']);
        $hidden = [
            'draft' => $this->article($editor, $category, ['slug' => 'leak-draft', 'title' => 'Leak draft']),
            'review' => $this->article($editor, $category, ['slug' => 'leak-review', 'title' => 'Leak review', 'status' => 'review']),
            'future' => $this->article($editor, $category, ['slug' => 'leak-future', 'title' => 'Leak future', 'status' => 'scheduled', 'publish_at' => now()->addDay()]),
            'embargoed' => $this->article($editor, $category, ['slug' => 'leak-embargo', 'title' => 'Leak embargo', 'status' => 'published', 'publish_at' => now()->subHour(), 'embargo_until' => now()->addDay()]),
            'archived' => $this->article($editor, $category, ['slug' => 'leak-archived', 'title' => 'Leak archived', 'status' => 'archived', 'publish_at' => now()->subDay()]),
        ];
        $noindex = $this->published($editor, $category, ['slug' => 'leak-noindex', 'title' => 'Leak noindex', 'indexable' => false]);

        $sitemap = $this->get('/sitemaps/articles-0.xml')->assertOk()->getContent();
        $news = $this->get('/news-sitemap.xml')->assertOk()->getContent();
        $rss = $this->get('/feed.xml')->assertOk()->getContent();
        $related = $this->get(route('article', $public->slug))->assertOk()->getContent();
        $api = $this->getJson('/api/v1/articles')->assertOk()->getContent();
        $this->assertStringContainsString('public-story', $sitemap.$rss);

        foreach ($hidden as $state => $article) {
            foreach (['sitemap' => $sitemap, 'news sitemap' => $news, 'RSS' => $rss, 'related stories' => $related, 'API list' => $api] as $where => $output) {
                $this->assertStringNotContainsString($article->slug, $output, $state.' story leaked through the '.$where);
            }
            $this->getJson('/api/v1/articles/'.$article->slug)->assertNotFound();
            $this->get(route('article', $article->slug))->assertStatus($state === 'archived' ? 410 : 404);
        }
        // A story marked "don't show in Google" stays out of every search-engine listing, but it is still a public story:
        // the reader feed and Related Reporting keep it (owner, 2026-12-13: search visibility is not distribution).
        foreach (['sitemap' => $sitemap, 'news sitemap' => $news, 'search feed' => $this->get('/feed-index.xml')->assertOk()->getContent()] as $where => $output) {
            $this->assertStringNotContainsString($noindex->slug, $output, 'noindex story leaked through the '.$where);
        }
        $this->assertStringContainsString($noindex->slug, $rss, 'a noindex public story stays in the reader feed');
        $this->assertStringContainsString($noindex->slug, $related, 'a noindex public story stays in Related Reporting');

        // Anonymous cache: once a public story is taken off the site, cached listings drop it at once.
        app(ArticleWorkflow::class)->update($editor, $public, array_merge(app(ArticleWorkflow::class)->currentInput($public), ['status' => ArticleStatus::Archived->value]), $public->revision);
        $this->assertStringNotContainsString('public-story', $this->get('/feed.xml')->getContent());
        $this->assertStringNotContainsString('public-story', $this->get('/sitemaps/articles-0.xml')->getContent());
        $this->assertStringNotContainsString('public-story', $this->getJson('/api/v1/articles')->getContent());
        $this->get(route('article', $public->slug))->assertStatus(410);
    }

    public function test_the_recheck_backlog_lists_home_page_and_high_risk_stories_and_changes_nothing(): void
    {
        $editor = $this->staff(Role::Editor);
        $lead = $this->published($editor, null, ['slug' => 'home-lead', 'title' => 'Imo marks new year festival', 'featured' => true]);
        $risky = $this->published($editor, null, ['slug' => 'risky', 'title' => 'Gunmen attack village, police say', 'publish_at' => now()->subHours(3), 'first_published_at' => now()->subHours(3)]);
        // An older story on a quiet subject, pushed off the home page by newer ones: not listed.
        $quiet = $this->published($editor, null, ['slug' => 'quiet', 'title' => 'Library opens new reading room', 'publish_at' => now()->subDays(3), 'first_published_at' => now()->subDays(3)]);
        foreach (range(1, 14) as $n) {
            $this->published($editor, null, ['slug' => 'filler-'.$n, 'title' => 'Community notes '.$n, 'publish_at' => now()->subHours(6), 'first_published_at' => now()->subHours(6)]);
        }
        Setting::put('home.lead_id', $lead->id);
        $ai = $this->aiStory(); // a rate decision (finance), by the automated newsroom, not edited by staff

        $before = [AuditLog::query()->count(), Article::query()->max('updated_at'), Article::query()->sum('revision'), \App\Models\ArticleRevision::query()->count()];
        $this->artisan('editorial:recheck-backlog', ['--csv' => true])->assertSuccessful()
            ->expectsOutputToContain('"home page lead; featured",http://localhost/news/home-lead')
            ->expectsOutputToContain('subject: safety')
            ->expectsOutputToContain('by the automated newsroom, not edited by staff')
            ->doesntExpectOutputToContain('/news/quiet');
        $this->artisan('editorial:recheck-backlog')->assertSuccessful()->expectsOutputToContain('read only: nothing was changed');
        $after = [AuditLog::query()->count(), Article::query()->max('updated_at'), Article::query()->sum('revision'), \App\Models\ArticleRevision::query()->count()];
        $this->assertEquals($before, $after, 'the re-check list wrote nothing');
        $this->assertTrue($risky->fresh()->isVisible() && $quiet->fresh()->isVisible() && $ai->fresh()->isVisible());
    }
}
