<?php

namespace Tests\Feature\Newsroom;

use App\Models\Article;
use App\Models\Category;
use App\Models\NewsroomPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Global coverage on the automated desk: where it may file (config newsroom_api.sections), the Autonomist Movements
 * section closed until the owner switches it on, every claim corroborated there, no editorials there, the neutrality
 * checklist there, and country tags from a package's `countries`. SIMULATION: source pages come from Http::fake.
 */
class CoverageDeskTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    /** @return array<string, mixed> the /packages/check answer */
    private function check(array $overrides): array
    {
        return $this->api('POST', '/packages/check', $this->validPackage($overrides), $this->researchSecret)->assertOk()->json();
    }

    private const NEUTRAL = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];

    public function test_the_migration_adds_the_sections_and_status_lists_the_desk_rules(): void
    {
        $this->assertTrue(Category::query()->where('slug', 'autonomist-movements')->whereNull('parent_id')->exists());
        $this->assertTrue(Category::query()->where('slug', 'asia')->exists());
        $this->assertTrue(Category::query()->where('slug', 'americas')->exists());

        $status = $this->api('GET', '/status', [], $this->researchSecret)->assertOk();
        $status->assertJsonPath('sections.closed', ['autonomist-movements'])
            ->assertJsonPath('sections.all_claims_corroborated', ['autonomist-movements'])
            ->assertJsonPath('sections.no_opinion', ['autonomist-movements'])
            ->assertJsonPath('sections.max_countries', 3);
        $this->assertContains('asia', $status->json('sections.allowed'));
        $this->assertContains('americas', $status->json('sections.allowed'));
    }

    public function test_a_section_outside_the_allowed_list_is_refused_and_regions_are_accepted(): void
    {
        Category::query()->create(['slug' => 'sponsored-features', 'name' => 'Sponsored features', 'description' => 'Paid.']);
        $answer = $this->check(['section' => 'sponsored-features']);
        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('may not file in section "sponsored-features"', implode(' ', $answer['gates']['G7']['reasons']));

        // A sub-section of an allowed section is allowed (elections under politics needs the neutrality checklist).
        $politics = $this->category('politics');
        $this->category('elections', $politics);
        $this->assertTrue($this->check(['section' => 'elections', 'neutrality' => self::NEUTRAL])['gates']['G7']['pass']);
        $this->assertTrue($this->check(['section' => 'asia'])['gates']['G7']['pass']);
        $this->assertTrue($this->check(['section' => 'americas'])['ok']);
    }

    public function test_the_movements_section_is_closed_until_the_owner_switches_it_on(): void
    {
        $closed = $this->check(['section' => 'autonomist-movements', 'neutrality' => self::NEUTRAL]);
        $this->assertFalse($closed['ok']);
        $this->assertStringContainsString('closed to the automated desk until the owner switches it on', implode(' ', $closed['gates']['G7']['reasons']));

        // Submitting it is refused and stored like any gate refusal.
        $this->api('POST', '/packages', $this->validPackage(['section' => 'autonomist-movements', 'neutrality' => self::NEUTRAL]), $this->researchSecret)
            ->assertStatus(422)->assertJsonPath('package.status', NewsroomPackage::REFUSED);
    }

    public function test_once_switched_on_every_claim_needs_two_websites_the_checklist_and_no_editorial(): void
    {
        config(['newsroom_api.sections.owner_switched.autonomist-movements' => true]);
        $this->api('GET', '/status', [], $this->researchSecret)->assertJsonPath('sections.closed', []);

        // validPackage's claim C2 is not consequential and rests on one website: fine in Business, refused here.
        $this->assertTrue($this->check([])['gates']['G3']['pass']);
        $single = $this->check(['section' => 'autonomist-movements', 'neutrality' => self::NEUTRAL]);
        $this->assertFalse($single['gates']['G3']['pass']);
        $this->assertStringContainsString('claim C2 is in a section where every claim needs corroboration', implode(' ', $single['gates']['G3']['reasons']));

        $claims = $this->validPackage()['claims'];
        $claims[1]['source_ids'] = ['S1', 'S2'];
        // The neutrality checklist is required in this section.
        $noChecklist = $this->check(['section' => 'autonomist-movements', 'claims' => $claims]);
        $this->assertFalse($noChecklist['gates']['G7']['pass']);
        $this->assertStringContainsString('needs the full neutrality checklist', implode(' ', $noChecklist['gates']['G7']['reasons']));

        // No house editorials in this section.
        $opinion = $this->check(['section' => 'autonomist-movements', 'claims' => $claims, 'neutrality' => self::NEUTRAL, 'kind' => 'opinion',
            'headline' => 'Editorial: Central Bank of Nigeria raises benchmark rate to 27.5 per cent']);
        $this->assertStringContainsString('writes no editorials in section "autonomist-movements"', implode(' ', $opinion['gates']['G7']['reasons']));

        $ok = $this->check(['section' => 'autonomist-movements', 'claims' => $claims, 'neutrality' => self::NEUTRAL]);
        $this->assertTrue($ok['ok'], implode(' | ', $ok['reasons']));
    }

    public function test_countries_become_topics_and_the_story_appears_on_each_country_page(): void
    {
        $id = $this->verifiedPackage(['countries' => ['ghana', 'cote-divoire']]);
        $this->assertSame(['ghana', 'cote-divoire'], NewsroomPackage::query()->findOrFail($id)->payload['countries']);
        $articleId = (int) $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');

        $article = Article::query()->with('tags')->findOrFail($articleId);
        $this->assertEqualsCanonicalizing(['ghana', 'cote-divoire'], $article->tags->pluck('slug')->all());
        $this->assertSame('Côte d’Ivoire', $article->tags->firstWhere('slug', 'cote-divoire')->name);
        $this->get('/countries/ghana')->assertOk()->assertSee($article->title);
        $this->get('/countries/cote-divoire')->assertOk()->assertSee($article->title);
        $this->get('/countries/kenya')->assertOk()->assertDontSee($article->title);
        // The story's own page links its topics to the country pages.
        $this->get($article->url())->assertOk();
    }

    public function test_countries_are_checked_and_optional(): void
    {
        $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['atlantis']]), $this->researchSecret)
            ->assertStatus(422)->assertJsonValidationErrors('countries.0');
        $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['ghana', 'togo', 'benin', 'niger']]), $this->researchSecret)
            ->assertStatus(422)->assertJsonValidationErrors('countries');
        $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['ghana', 'ghana']]), $this->researchSecret)
            ->assertStatus(422)->assertJsonValidationErrors('countries.0');

        // Without places (absent or null) the stored package has no `countries` key, so its content hash is unchanged.
        $plain = $this->check([]);
        $withNull = $this->check(['countries' => null]);
        $this->assertSame($plain['content_hash'], $withNull['content_hash']);
        $this->assertNotSame($plain['content_hash'], $this->check(['countries' => ['ghana']])['content_hash']);
    }
}
