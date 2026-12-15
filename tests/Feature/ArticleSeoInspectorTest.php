<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Media;
use App\Models\Tag;
use App\Models\User;
use App\Services\Seo\ArticleSeoInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Per-story search checks (SEO programme, phase 5): shown to editors beside the story and on
 * the SEO page. They are advice only and never hold, block or change a story.
 */
class ArticleSeoInspectorTest extends TestCase
{
    use RefreshDatabase;

    private function photo(User $user, int $width, array $attributes = []): Media
    {
        return Media::create(array_merge([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => $width, 'height' => (int) round($width * 9 / 16), 'sha256' => Str::random(64), 'alt' => 'Voters queue at a polling unit',
            'credit' => 'Staff', 'license' => 'Own', 'scan_status' => 'clean', 'uploaded_by' => $user->id,
            'variants' => [['format' => 'jpeg', 'width' => min($width, 1200), 'height' => 675, 'path' => 'media/x/1200.jpg']],
        ], $attributes));
    }

    /** @return list<string> */
    private function messages(Article $article, string $level): array
    {
        return array_values(array_map(fn ($i) => $i[1], array_filter(
            app(ArticleSeoInspector::class)->inspect($article->fresh()),
            fn ($i) => $i[0] === $level,
        )));
    }

    public function test_a_well_prepared_story_has_no_problems(): void
    {
        $author = $this->staff(Role::Editor);
        $article = $this->published($author, $this->category('seo-desk'), [
            'title' => 'Tribunal hears Ondo governorship petition',
            'excerpt' => 'Lawyers for the petitioner asked the tribunal to order a recount in four local government areas, citing missing result sheets.',
            'sources' => 'Tribunal hearing notice, 14 December 2026',
            'word_count' => 640,
            'lead_media_id' => $this->photo($author, 1600)->id,
        ]);
        $article->tags()->attach(Tag::create(['name' => 'Ondo', 'slug' => 'ondo-seo'])->id);

        $this->assertSame([], app(ArticleSeoInspector::class)->inspect($article->fresh()));
    }

    public function test_problems_are_labelled_must_fix_or_recommendation(): void
    {
        $author = $this->staff(Role::Editor);
        $desk = $this->category('seo-desk');
        $this->published($author, $desk, ['title' => 'Senate passes the budget', 'excerpt' => 'Other story summary.']);
        $draft = $this->article($author, $desk, ['slug' => 'not-yet-out']);
        $article = $this->published($author, $desk, [
            'title' => 'Senate passes the budget',
            'seo_title' => '',
            'excerpt' => 'Too short.',
            'sources' => null,
            'word_count' => 120,
            'body' => "See [the earlier story](/news/{$draft->slug}) for background.",
            'lead_media_id' => $this->photo($author, 800, ['credit' => null])->id,
            'indexable' => false,
        ]);

        $must = $this->messages($article, 'error');
        $this->assertContains('Another public story has the same title. Give this one its own SEO title.', $must);
        $this->assertContains('No sources cited.', $must);
        $this->assertContains('Links to a story that is not public: /news/not-yet-out', $must);

        $advice = $this->messages($article, 'warn');
        $this->assertContains('Meta description is short (10 characters).', $advice);
        $this->assertContains('Short story: 120 words.', $advice);
        $this->assertContains('Lead photo is 800 px wide; Google Discover asks for at least 1200 px.', $advice);
        $this->assertContains('Lead photo is missing its credit or licence.', $advice);

        $notes = $this->messages($article, 'info');
        $this->assertContains('Kept out of Google (noindex) by the newsroom.', $notes);
        $this->assertContains('No topic tags (tags power topic pages and related links).', $notes);

        $this->assertSame(['error' => 'Must fix', 'warn' => 'Recommendation', 'info' => 'Note'], ArticleSeoInspector::LABELS);
        $this->assertSame('Fine', ArticleSeoInspector::label('ok'));
    }

    public function test_title_advice_measures_the_whole_result_title_and_the_preview_uses_the_same_limit(): void
    {
        $author = $this->staff(Role::Editor);
        $suffix = ' | '.config('app.name');
        $this->assertSame($suffix, ArticleSeoInspector::titleSuffix());
        $budget = ArticleSeoInspector::TITLE_MAX - mb_strlen($suffix);
        $this->assertSame($budget, ArticleSeoInspector::titleBudget());

        // Short enough on its own (under 60), too long once the site name is added: advice, worded as a possibility.
        $long = $this->published($author, $this->category('seo-desk'), ['title' => str_pad('Governors meet over revenue sharing', $budget + 1, ' x')]);
        $titleAdvice = array_values(array_filter($this->messages($long, 'warn'), fn ($m) => str_starts_with($m, 'The title in search results')));
        $this->assertCount(1, $titleAdvice);
        $this->assertStringContainsString('may be cut short (Google cuts titles to fit the screen width)', $titleAdvice[0]);
        $this->assertStringContainsString('up to about '.$budget.' characters', $titleAdvice[0]);

        // Exactly at the budget: no advice. A shorter SEO title fixes a long headline; one of only spaces does not count.
        $fits = $this->published($author, $this->category('seo-desk'), ['title' => str_repeat('a', $budget)]);
        $this->assertSame([], array_filter($this->messages($fits, 'warn'), fn ($m) => str_starts_with($m, 'The title in search results')));
        $long->forceFill(['seo_title' => 'Governors meet on revenue'])->save();
        $this->assertSame([], array_filter($this->messages($long, 'warn'), fn ($m) => str_starts_with($m, 'The title in search results')));
        $long->forceFill(['seo_title' => '   '])->save();
        $this->assertSame(trim($long->title), ArticleSeoInspector::searchTitle($long->fresh()));

        // The editor's preview gets the same numbers from the server.
        $this->signIn($author)->get(route('admin.edit', $long))->assertOk()
            ->assertSee('data-title-max="'.ArticleSeoInspector::TITLE_MAX.'"', false)
            ->assertSee('data-description-max="'.ArticleSeoInspector::DESCRIPTION_MAX.'"', false)
            ->assertSee('data-slug-max="'.\App\Support\ArticleSlug::MAX_LENGTH.'"', false)
            ->assertSee('data-suffix="'.e($suffix).'"', false)
            ->assertSee('data-count="'.$budget.'"', false)
            ->assertSee(ArticleSeoInspector::HOUSE_GUIDELINES_NOTE);
    }

    public function test_duplicates_are_found_the_same_way_in_the_editor_and_on_the_seo_page(): void
    {
        $author = $this->staff(Role::Editor);
        $desk = $this->category('seo-desk');
        $first = $this->published($author, $desk, ['title' => 'Assembly passes the water budget', 'sources' => 'Order paper']);
        $second = $this->published($author, $desk, ['title' => '  assembly passes   the WATER budget ', 'sources' => 'Order paper']);
        // Accented letters stay distinct in both places.
        $accented = $this->published($author, $desk, ['title' => 'Ọ̀yọ́ assembly sits on Monday', 'sources' => 'Order paper']);
        $plain = $this->published($author, $desk, ['title' => 'Oyo assembly sits on Monday', 'sources' => 'Order paper']);
        $taken = 'Another public story has the same title. Give this one its own SEO title.';

        foreach ([$first, $second] as $story) {
            $this->assertContains($taken, $this->messages($story, 'error'));
        }
        foreach ([$accented, $plain] as $story) {
            $this->assertNotContains($taken, $this->messages($story, 'error'));
        }

        $rows = collect(app(\App\Services\Seo\SeoAuditor::class)->run()['articles'])->keyBy(fn ($row) => $row['article']->id);
        $flagged = fn (Article $a) => in_array(['error', $taken], $rows[$a->id]['issues'] ?? [], true);
        $this->assertTrue($flagged($first));
        $this->assertTrue($flagged($second));
        $this->assertFalse($flagged($accented));
        $this->assertFalse($flagged($plain));
    }

    public function test_clickbait_headlines_get_a_recommendation_but_acronyms_do_not(): void
    {
        $author = $this->staff(Role::Editor);
        $bait = $this->published($author, $this->category('seo-desk'), ['title' => "You won't believe WHAT THE MINISTER REVEALED ABOUT BUDGETS!"]);
        $advice = $this->messages($bait, 'warn');
        $this->assertContains('Headline uses an exclamation mark; news headlines read as more trustworthy without one.', $advice);
        $this->assertContains('Headline has several words in capitals.', $advice);
        $this->assertContains('Headline uses "you won\'t believe", which reads as clickbait. Say what happened instead.', $advice);

        foreach (['INEC and APC dispute Kano figures', 'IPOB ESN DSS clash in Owerri', 'Court hears NNPC CEO APC case', 'This is why fuel prices rose in December'] as $title) {
            $plain = $this->published($author, $this->category('seo-desk'), ['title' => $title]);
            $this->assertSame([], array_filter($this->messages($plain, 'warn'), fn ($m) => str_starts_with($m, 'Headline')), $title);
        }
        $shouting = $this->published($author, $this->category('seo-desk'), ['title' => 'Minister REVEALS SHOCKING BUDGET DETAILS today']);
        $this->assertContains('Headline has several words in capitals.', $this->messages($shouting, 'warn'));
    }

    public function test_checks_never_change_the_story(): void
    {
        $author = $this->staff(Role::Editor);
        $article = $this->published($author, $this->category('seo-desk'), ['title' => 'SHOUTED HEADLINE IN CAPITALS!', 'sources' => null]);
        $before = $article->fresh()->getAttributes();

        $this->assertNotSame([], app(ArticleSeoInspector::class)->inspect($article->fresh()));
        $this->assertSame($before, $article->fresh()->getAttributes());
    }

    public function test_the_editor_shows_a_search_preview_and_the_checks_as_advice(): void
    {
        $editor = $this->staff(Role::Editor);
        $article = $this->published($editor, $this->category('seo-desk'), ['title' => 'Budget passes', 'sources' => null]);

        $this->signIn($editor)->get(route('admin.edit', $article))->assertOk()
            ->assertSee('data-serp-preview', false)
            ->assertSee('data-current-slug="'.$article->slug.'"', false)
            ->assertSee('Search checks')
            ->assertSee('Must fix')
            ->assertSee('No sources cited.')
            ->assertSee('These checks never stop or delay publishing.');

        $this->signIn($editor)->get(route('admin.create'))->assertOk()
            ->assertSee('data-serp-preview', false)
            ->assertDontSee('Search checks');
    }

    public function test_the_seo_page_uses_the_same_checks_and_labels(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->published($editor, $this->category('seo-desk'), ['title' => 'Unsourced report on fuel prices', 'sources' => null]);

        $this->signIn($editor)->get(route('admin.seo'))->assertOk()
            ->assertSee('Unsourced report on fuel prices')
            ->assertSee('Must fix')
            ->assertSee('No sources cited.')
            ->assertSee('No other story links here in its text (automatic links are not counted).');
    }
}
