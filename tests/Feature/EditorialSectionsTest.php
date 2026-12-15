<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Services\ContentCache;
use App\Support\EditorialSections;
use App\Support\Navigation;
use App\Support\Robots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Editorial sections (register item ENG-07, config/editorial_sections.php): rule-drawn standing pages that open only
 * once they have real stories. A closed section is never an indexable page and never shows an empty block anywhere.
 */
class EditorialSectionsTest extends TestCase
{
    use RefreshDatabase;

    /** The eight sections named in docs/ENGINEERING-REGISTER.md, row ENG-07, in that order. */
    private const NAMES = ['Beyond the Headlines', 'Global Watch', 'The Unreported World', 'Africa Unfiltered', 'Global Investigations', 'Power & Accountability', 'Heritage & Identity', 'Science & Innovation'];

    private function section(string $slug, ?string $parent = null): Category
    {
        return Category::query()->where('slug', $slug)->first() ?? $this->category($slug, $parent ? $this->category($parent) : null);
    }

    /** @param array<string, mixed> $attributes */
    private function story(string $section, array $attributes = []): Article
    {
        return $this->published($this->staff(), $this->section($section), $attributes + ['title' => 'Story '.uniqid()]);
    }

    public function test_the_register_names_eight_sections_each_with_rules_and_an_intro(): void
    {
        $this->assertSame(self::NAMES, array_values(array_map(fn (array $s) => $s['title'], EditorialSections::all())));
        foreach (EditorialSections::all() as $slug => $section) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]{1,80}$/', $slug);
            $this->assertNotSame([], $section['rules'], $slug);
            $this->assertNotSame('', trim($section['intro']), $slug);
            $this->assertNotSame('', trim($section['description']), $slug);
        }
    }

    public function test_a_section_without_stories_is_noindex_says_so_and_is_nowhere_else(): void
    {
        config(['site.indexable' => true]);
        $this->category('politics');
        $page = $this->get('/sections/science-and-innovation')->assertOk()
            ->assertSee('<title>Science &amp; Innovation | '.config('app.name').'</title>', false)
            ->assertSee('<meta name="robots" content="'.Robots::NOINDEX.'">', false)
            ->assertSee('The first stories for this section are being prepared.')
            ->assertSee('<link rel="canonical" href="'.route('section', 'science-and-innovation').'">', false);
        $this->assertSame(1, substr_count($page->getContent(), '<h1'));
        $this->assertFalse(EditorialSections::isOpen('science-and-innovation'));

        // Not in the sitemap, the menu or the front page.
        $this->assertStringNotContainsString('science-and-innovation', $this->get(route('sitemap.shard', 'pages'))->getContent());
        $this->assertStringNotContainsString('science-and-innovation', json_encode(Navigation::build(), JSON_UNESCAPED_SLASHES));
        $this->story('science', ['title' => 'Lone science story']);
        app(ContentCache::class)->bump();
        $this->get('/')->assertOk()->assertDontSee('Science &amp; Innovation', false);
    }

    public function test_a_section_opens_at_three_published_stories_and_lists_only_matching_public_ones(): void
    {
        config(['site.indexable' => true]);
        $science = $this->story('science', ['title' => 'Lagos lab maps malaria resistance', 'publish_at' => now()->subHours(1)]);
        $tech = $this->story('technology', ['title' => 'Kano start-up builds a solar inverter', 'publish_at' => now()->subHours(2)]);
        $this->story('science', ['title' => 'Draft science story', 'status' => 'draft']);
        $this->story('science', ['title' => 'Scheduled science story', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $this->story('science', ['title' => 'Sponsored science story', 'kind' => 'sponsored', 'sponsor' => 'Acme Labs']);
        $this->story('business', ['title' => 'Naira steadies at the official window']);

        // Two stories: still closed.
        $this->assertFalse(EditorialSections::isOpen('science-and-innovation'));
        $this->get('/sections/science-and-innovation')->assertOk()
            ->assertSee('<meta name="robots" content="'.Robots::NOINDEX.'">', false)
            ->assertSeeInOrder([$science->title, $tech->title]);

        $third = $this->story('science', ['title' => 'Enugu university tests drought-resistant cassava', 'publish_at' => now()->subHours(3)]);
        app(ContentCache::class)->bump();
        $this->assertTrue(EditorialSections::isOpen('science-and-innovation'));
        $this->get('/sections/science-and-innovation')->assertOk()
            ->assertSee('<meta name="robots" content="'.Robots::INDEX.'">', false)
            ->assertSeeInOrder([$science->title, $tech->title, $third->title])
            ->assertSee(EditorialSections::get('science-and-innovation')['intro'])
            ->assertSee('"@type":"CollectionPage"', false)
            ->assertDontSee('Draft science story')->assertDontSee('Scheduled science story')
            ->assertDontSee('Sponsored science story')->assertDontSee('Naira steadies');

        // Open: in the sitemap and the menu.
        $this->assertStringContainsString(route('section', 'science-and-innovation'), $this->get(route('sitemap.shard', 'pages'))->getContent());
        $this->assertStringContainsString(route('section', 'science-and-innovation'), json_encode(Navigation::build(), JSON_UNESCAPED_SLASHES));
        $this->get('/sections')->assertOk()->assertSee(route('section', 'science-and-innovation'), false);
    }

    public function test_rules_match_by_kind_and_by_topic(): void
    {
        $analysis = $this->story('business', ['title' => 'Analysis: why the naira fell', 'kind' => 'analysis']);
        $explainer = $this->story('politics', ['title' => 'Explainer: how a bill becomes law', 'kind' => 'explainer']);
        $this->story('business', ['title' => 'Plain news story', 'kind' => 'news']);
        $this->assertEqualsCanonicalizing([$analysis->id, $explainer->id], EditorialSections::stories('beyond-the-headlines')->pluck('id')->all());

        $unreported = $this->story('africa', ['title' => 'Flooded schools in rural Chad reopen']);
        $unreported->tags()->attach(Tag::query()->create(['slug' => 'unreported-world', 'name' => 'Unreported world']));
        $this->story('africa', ['title' => 'Untagged Africa story']);
        $this->assertSame([$unreported->id], EditorialSections::stories('the-unreported-world')->pluck('id')->all());
    }

    public function test_pages_beyond_the_last_are_not_found_and_unknown_slugs_are_404(): void
    {
        $this->get('/sections/beyond-the-headlines?page=2')->assertNotFound();
        $this->get('/sections/no-such-section')->assertNotFound();
    }

    public function test_a_database_section_with_the_same_slug_wins(): void
    {
        $category = $this->category('global-watch');
        $this->get('/sections/global-watch')->assertOk()->assertSee($category->description)
            ->assertDontSee(EditorialSections::get('global-watch')['intro']);
    }

    public function test_a_story_links_to_the_open_sections_it_belongs_to(): void
    {
        $stories = collect(range(1, 3))->map(fn ($i) => $this->story('science', ['title' => 'Science story '.$i]));
        app(ContentCache::class)->bump();
        $this->get($stories->first()->url())->assertOk()
            ->assertSee('<a href="'.route('section', 'science-and-innovation').'">Science &amp; Innovation</a>', false);

        // A section that is not open is not linked from its stories.
        $africa = $this->story('africa', ['title' => 'Only Africa story']);
        $this->get($africa->url())->assertOk()->assertDontSee(route('section', 'africa-unfiltered'), false);
    }
}
