<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Category;
use App\Models\Country;
use App\Models\Election;
use App\Models\PublicProject;
use App\Models\Tag;
use App\Support\Hubs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Durable coverage hubs (config/hubs.php, audit brief 2026-12-13 item 11): persistent pages, rule-drawn story lists,
 * honest empty states, links from stories and sections, and nothing unpublished leaking onto them.
 */
class CoverageHubsTest extends TestCase
{
    use RefreshDatabase;

    private const HUBS = ['imo-south-east-promises', 'igbo-culture-diaspora', 'nigeria-elections-explained'];

    private function section(string $slug, ?string $parent = null): Category
    {
        return Category::query()->where('slug', $slug)->first() ?? $this->category($slug, $parent ? $this->category($parent) : null);
    }

    private function tag(string $slug, string $name): Tag
    {
        return Tag::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
    }

    private function liveProject(string $title, string $state, bool $live = true, array $extra = []): PublicProject
    {
        $project = new PublicProject($extra + ['title' => $title, 'sector' => 'roads', 'state' => $state, 'project_status' => 'ongoing',
            'agency' => 'Ministry of Works', 'official_url' => 'https://example.gov.ng/budget']);
        $project->forceFill(['slug' => \Illuminate\Support\Str::slug($title), 'status' => $live ? 'published' : 'draft',
            'verified_at' => $live ? now() : null, 'published_at' => $live ? now() : null])->save();

        return $project;
    }

    private function link(Article $article, PublicProject $project): void
    {
        DB::table('article_politics')->insert(['article_id' => $article->id, 'politicable_type' => $project->getMorphClass(), 'politicable_id' => $project->id]);
    }

    public function test_each_hub_has_a_persistent_page_with_title_breadcrumbs_desk_and_an_honest_empty_state(): void
    {
        $this->category('politics');
        foreach (self::HUBS as $slug) {
            $hub = Hubs::get($slug);
            $page = $this->get('/hubs/'.$slug)->assertOk()
                ->assertSee('<title>'.e($hub['title']).' | '.config('app.name').'</title>', false)
                ->assertSee('<meta name="description" content="'.e($hub['description']).'">', false)
                ->assertSee('<link rel="canonical" href="'.route('hub', $slug).'">', false)
                ->assertSee('"@type":"BreadcrumbList"', false)
                ->assertSee('aria-label="Breadcrumb"', false)
                ->assertSee($hub['desk'])->assertSee('The Naija Mirror Newsroom')
                ->assertSee('Coverage is coming.')
                // An empty hub is kept out of search indexes rather than offered as a thin page.
                ->assertSee('<meta name="robots" content="noindex,follow">', false);
            // One main heading, and the intro is in plain sentences.
            $this->assertSame(1, substr_count($page->getContent(), '<h1'));
            $page->assertSee($hub['intro'][0]);
        }
        $this->get('/hubs/no-such-hub')->assertNotFound();
        $this->get('/hubs/Imo')->assertNotFound();
    }

    public function test_the_culture_hub_lists_matching_published_stories_only(): void
    {
        config(['site.indexable' => true]);
        $author = $this->staff();
        $culture = $this->published($author, $this->section('igbo-culture'), ['title' => 'New Yam festival returns to Mbaise', 'publish_at' => now()->subHours(3)]);
        $explainer = $this->published($author, $this->section('igbo-heritage'), ['title' => 'Explainer: what the Nri kingdom was', 'kind' => 'explainer', 'publish_at' => now()->subHours(5)]);
        $crossListed = $this->published($author, $this->section('business'), ['title' => 'Igbo traders in Ghana form an association', 'publish_at' => now()->subHours(4)]);
        $crossListed->tags()->attach($this->tag('igbo-diaspora', 'Igbo diaspora'));
        $draft = $this->article($author, $this->section('igbo-culture'), ['title' => 'Draft Ofala story']);
        $scheduled = $this->published($author, $this->section('igbo-culture'), ['title' => 'Scheduled Ofala story', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $embargoed = $this->published($author, $this->section('igbo-culture'), ['title' => 'Embargoed festival story', 'embargo_until' => now()->addDay()]);
        $unrelated = $this->published($author, $this->section('business'), ['title' => 'Naira steadies at the official window']);

        $page = $this->get('/hubs/igbo-culture-diaspora')->assertOk()
            ->assertSee('Key stories')->assertSee($explainer->title)
            ->assertSee('Latest reporting')->assertSeeInOrder([$culture->title, $crossListed->title])
            ->assertDontSee($draft->title)->assertDontSee($scheduled->title)->assertDontSee($embargoed->title)->assertDontSee($unrelated->title)
            ->assertDontSee('Coverage is coming.')
            // Three stories: the page may be indexed.
            ->assertSee('<meta name="robots" content="index,follow,max-image-preview:large">', false);
        $this->assertStringNotContainsString(route('article', $draft->slug), $page->getContent());
    }

    public function test_the_south_east_hub_draws_on_accountability_reporting_and_shows_only_verified_tracker_records(): void
    {
        $author = $this->staff();
        $this->category('politics');
        $imo = $this->tag('imo', 'Imo');
        $tagged = $this->published($author, $this->section('accountability'), ['title' => 'Owerri road works checked against the budget']);
        $tagged->tags()->attach($imo);
        $untagged = $this->published($author, $this->section('accountability'), ['title' => 'Lagos drainage budget questioned']);
        $news = $this->published($author, $this->section('south-east'), ['title' => 'Market fire in Onitsha', 'kind' => 'news']);
        $analysis = $this->published($author, $this->section('south-east'), ['title' => 'Analysis: what Enugu spent on water', 'kind' => 'analysis']);

        // The tracker is empty at first and says so.
        $this->get('/hubs/imo-south-east-promises')->assertOk()->assertSee('The first verified records are being added.');

        $project = $this->liveProject('Owerri–Okigwe road rehabilitation', 'Imo', extra: ['budget_ngn' => 5_000_000_000, 'promise_text' => 'The road will be finished this year.']);
        $draft = $this->liveProject('Draft Orlu bridge', 'Imo', live: false);
        $this->liveProject('Lekki coastal road', 'Lagos');
        $linked = $this->published($author, $this->section('business'), ['title' => 'Contractor returns to Owerri–Okigwe road']);
        $this->link($linked, $project);
        $linkedToDraft = $this->published($author, $this->section('business'), ['title' => 'Story linked to an unverified record']);
        $this->link($linkedToDraft, $draft);
        // Links made in the newsroom screens refresh the public cache (PoliticsController::audit); here they are direct.
        app(\App\Services\ContentCache::class)->bump();

        $this->get('/hubs/imo-south-east-promises')->assertOk()
            ->assertSee($tagged->title)->assertSee($analysis->title)->assertSee($linked->title)
            ->assertDontSee($untagged->title)->assertDontSee($news->title)->assertDontSee($linkedToDraft->title)
            ->assertSee('<caption>', false)->assertSee('<th scope="row">', false)
            ->assertSee('Owerri–Okigwe road rehabilitation')->assertSee('The road will be finished this year.')
            // No document for the amount, so no figure.
            ->assertSee('Not verified')->assertDontSee('₦5bn')
            ->assertDontSee('Draft Orlu bridge')->assertDontSee('Lekki coastal road')
            ->assertDontSee('The first verified records are being added.');
    }

    public function test_the_elections_hub_lists_election_reporting_explainers_and_verified_election_records(): void
    {
        $author = $this->staff();
        $elections = $this->section('elections', 'politics');
        $nigeria = $this->section('nigeria', 'politics');
        $report = $this->published($author, $elections, ['title' => 'Voters queue in Ekiti governorship poll', 'kind' => 'news']);
        $explainer = $this->published($author, $nigeria, ['title' => 'Explainer: how a voter card is collected', 'kind' => 'explainer']);
        $news = $this->published($author, $nigeria, ['title' => 'Senate passes a supplementary budget', 'kind' => 'news']);

        $ng = new Country(['name' => 'Nigeria', 'iso_code' => 'NG']);
        $ng->forceFill(['slug' => 'nigeria'])->save();
        $live = new Election(['country_id' => $ng->id, 'name' => '2027 presidential election', 'election_type' => 'presidential', 'official_url' => 'https://inecnigeria.org']);
        $live->forceFill(['slug' => '2027-presidential', 'status' => 'published', 'verified_at' => now(), 'published_at' => now()])->save();
        $unverified = new Election(['country_id' => $ng->id, 'name' => 'Unverified by-election', 'election_type' => 'by_election']);
        $unverified->forceFill(['slug' => 'unverified-by-election', 'status' => 'published'])->save();

        $this->get('/hubs/nigeria-elections-explained')->assertOk()
            ->assertSee($report->title)->assertSee($explainer->title)->assertDontSee($news->title)
            ->assertSee('Election records')->assertSee('2027 presidential election')->assertDontSee('Unverified by-election')
            ->assertSee(route('politics.topic', 'elections'));
    }

    public function test_stories_and_sections_link_to_their_hub(): void
    {
        $author = $this->staff();
        $story = $this->published($author, $this->section('igbo-culture'), ['title' => 'Igbo language week opens in Enugu']);
        $other = $this->published($author, $this->section('business'), ['title' => 'Bank results season begins']);

        $this->get($story->url())->assertOk()->assertSee('Part of our coverage')
            ->assertSee('href="'.route('hub', 'igbo-culture-diaspora').'"', false);
        $this->get($other->url())->assertOk()->assertDontSee('Part of our coverage');
        $this->get('/sections/igbo-culture')->assertOk()->assertSee('In focus:')->assertSee(route('hub', 'igbo-culture-diaspora'));
        $this->get('/sections/igbo')->assertOk()->assertSee(route('hub', 'igbo-culture-diaspora'));
        $this->get('/sections/business')->assertOk()->assertDontSee('In focus:');
        $this->get('/accountability')->assertOk()->assertSee(route('hub', 'imo-south-east-promises'));
    }

    public function test_the_sitemap_lists_a_hub_only_once_it_has_enough_to_show(): void
    {
        config(['site.indexable' => true]);
        $author = $this->staff();
        $this->get('/sitemaps/pages.xml')->assertOk()->assertDontSee('/hubs/igbo-culture-diaspora');

        foreach (['One', 'Two', 'Three'] as $n) {
            $this->published($author, $this->section('igbo-diaspora'), ['title' => "Diaspora story $n"]);
        }
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee(route('hub', 'igbo-culture-diaspora'))->assertDontSee('/hubs/nigeria-elections-explained');

        // A verified tracker record is enough for the South East hub.
        $this->liveProject('Owerri–Okigwe road rehabilitation', 'Imo');
        app(\App\Services\ContentCache::class)->bump();
        $this->get('/sitemaps/pages.xml')->assertOk()->assertSee(route('hub', 'imo-south-east-promises'));
    }

    public function test_hub_rules_only_name_sections_and_topics_and_every_hub_has_the_required_parts(): void
    {
        foreach (Hubs::all() as $slug => $hub) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]{1,80}$/', $slug);
            foreach (['title', 'kicker', 'parent', 'description', 'intro', 'desk', 'rules', 'empty'] as $key) {
                $this->assertNotEmpty($hub[$key] ?? null, "$slug: $key");
            }
            $this->assertLessThanOrEqual(160, mb_strlen($hub['description']), "$slug: description length");
            foreach ($hub['rules'] as $rule) {
                $this->assertSame([], array_diff(array_keys($rule), ['sections', 'topics', 'kinds']), "$slug: unknown rule key");
                foreach ($rule['kinds'] ?? [] as $kind) {
                    $this->assertNotNull(\App\Enums\ArticleKind::tryFrom($kind), "$slug: kind $kind");
                }
            }
        }
        // Named desks are newsroom desks, never invented people.
        $this->assertSame(['Accountability and South-East desk', 'Igbo News desk', 'Politics desk'], array_values(array_map(fn ($h) => $h['desk'], Hubs::all())));
    }

    public function test_staff_screens_still_require_sign_in(): void
    {
        $this->get('/admin/politics/projects')->assertRedirect('/login');
        $this->signIn($this->staff(Role::Author))->post('/admin/politics/projects', ['title' => 'x'])->assertForbidden();
    }
}
