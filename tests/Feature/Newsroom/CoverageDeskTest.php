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
        // validPackage() stamps its dates from now(); several tests compare the content hashes of
        // packages built at different moments, so the clock must not tick between them.
        $this->freezeSecond();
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
            ->assertJsonPath('sections.movements_open', false)
            // Owner, 2026-12-13: no section needs two websites for every background claim any more.
            ->assertJsonPath('sections.all_claims_corroborated', [])
            ->assertJsonPath('sections.no_opinion', ['autonomist-movements', 'igbo'])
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

    public function test_the_nigerian_politics_sub_sections_are_accepted_and_fact_check_and_investigations_are_refused(): void
    {
        // 2026-12-17: the desk files Nigerian politics in nigeria, elections, governance or public-policy. They resolve
        // through their parent (politics), so G7 accepts them (with the neutrality checklist politics needs).
        $politics = $this->category('politics');
        foreach (['nigeria', 'elections', 'governance', 'public-policy', 'fact-check', 'investigations'] as $slug) {
            $this->category($slug, $politics);
        }
        foreach (['nigeria', 'elections', 'governance', 'public-policy'] as $slug) {
            $answer = $this->check(['section' => $slug, 'neutrality' => self::NEUTRAL]);
            $this->assertTrue($answer['gates']['G7']['pass'], $slug.': '.implode(' ', $answer['gates']['G7']['reasons']));
            // ... and, as in politics, not without the checklist.
            $this->assertStringContainsString('needs the full neutrality checklist', implode(' ', $this->check(['section' => $slug])['gates']['G7']['reasons']), $slug);
        }

        // A story there would read as a fact-check verdict or an investigation without the human workflow: refused,
        // although politics, their parent, is allowed.
        foreach (['fact-check', 'investigations'] as $slug) {
            $answer = $this->check(['section' => $slug, 'neutrality' => self::NEUTRAL]);
            $this->assertFalse($answer['ok'], $slug);
            $this->assertStringContainsString('may not file in section "'.$slug.'"', implode(' ', $answer['gates']['G7']['reasons']));
            $this->api('POST', '/packages', $this->validPackage(['section' => $slug, 'neutrality' => self::NEUTRAL]), $this->researchSecret)
                ->assertStatus(422)->assertJsonPath('package.status', NewsroomPackage::REFUSED);
        }
        // A sub-section of one is refused too; /status lists them so the PC can plan.
        $this->category('fact-check-2027', Category::query()->where('slug', 'fact-check')->firstOrFail());
        $this->assertFalse($this->check(['section' => 'fact-check-2027', 'neutrality' => self::NEUTRAL])['gates']['G7']['pass']);
        $this->api('GET', '/status', [], $this->researchSecret)->assertJsonPath('sections.human_only', ['fact-check', 'investigations']);

        // Security review: the database matches slugs without regard to case or trailing spaces, the section rules compare
        // exact strings. Another spelling is brought to the one spelling first, so it meets the same rules ...
        foreach (['Fact-Check', ' fact-check ', 'INVESTIGATIONS'] as $spelling) {
            $answer = $this->check(['section' => $spelling, 'neutrality' => self::NEUTRAL]);
            $this->assertFalse($answer['ok'], $spelling);
            $this->assertStringContainsString('may not file in section', implode(' ', $answer['gates']['G7']['reasons']), $spelling);
        }
        // ... and an allowed section in capitals still works ...
        $this->assertTrue($this->check(['section' => 'Elections ', 'neutrality' => self::NEUTRAL])['gates']['G7']['pass']);
        // ... while a section that is not a slug at all is refused before any gate runs.
        foreach (['fact check', 'fact_check', "fact-check\u{00A0}"] as $odd) {
            $this->api('POST', '/packages', $this->validPackage(['section' => $odd, 'neutrality' => self::NEUTRAL]), $this->researchSecret)
                ->assertStatus(422);
        }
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

        // validPackage's claim C2 is not consequential and rests on one website: fine in Business, and since the owner's
        // decision of 2026-12-13 ("Remove blockade restriction on my platform") fine here too.
        $this->assertTrue($this->check([])['gates']['G3']['pass']);
        $single = $this->check(['section' => 'autonomist-movements', 'neutrality' => self::NEUTRAL]);
        $this->assertTrue($single['gates']['G3']['pass'], implode(' ', $single['gates']['G3']['reasons']));

        $claims = $this->validPackage()['claims'];
        $claims[1]['source_ids'] = ['S1', 'S2'];
        // The neutrality checklist is required in this section.
        $noChecklist = $this->check(['section' => 'autonomist-movements', 'claims' => $claims]);
        $this->assertFalse($noChecklist['gates']['G7']['pass']);
        $this->assertStringContainsString('needs the full neutrality checklist', implode(' ', $noChecklist['gates']['G7']['reasons']));

        // No house editorials in this section.
        $opinion = $this->check(['section' => 'autonomist-movements', 'claims' => $claims, 'neutrality' => self::NEUTRAL, 'kind' => 'opinion',
            'headline' => 'Editorial: Central Bank of Nigeria raises benchmark rate to 27.5 per cent']);
        $this->assertStringContainsString('writes no editorials about separatist or autonomist movements', implode(' ', $opinion['gates']['G7']['reasons']));

        // A story in the section must say what it is.
        $unmarked = $this->check(['section' => 'autonomist-movements', 'claims' => $claims, 'neutrality' => self::NEUTRAL]);
        $this->assertStringContainsString('set "movement": true', implode(' ', $unmarked['gates']['G7']['reasons']));

        $ok = $this->check(['section' => 'autonomist-movements', 'claims' => $claims, 'neutrality' => self::NEUTRAL, 'movement' => true]);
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
        // A place the site does not cover is left out with a warning, not a refusal of the whole story (movements desk fix
        // of 2026-12-13); the stored package is the one without it.
        $unknown = $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['atlantis']]), $this->researchSecret)->assertOk();
        $this->assertStringContainsString('"atlantis" is not a place the site covers', (string) $unknown->json('warnings.0'));
        $this->assertSame($this->check([])['content_hash'], $unknown->json('content_hash'));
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

    /** The valid package with a sentence naming a watched movement in its body (a movement story by its text). */
    private function namingIpob(array $overrides = []): array
    {
        return ['body' => self::BODY."\n\nThe committee did not discuss the security situation in the south-east, where IPOB has called for protests."] + $overrides;
    }

    public function test_while_closed_movement_stories_are_refused_in_every_section(): void
    {
        $this->category('africa');
        foreach ([$this->namingIpob(), $this->namingIpob(['section' => 'africa']), ['movement' => true, 'section' => 'africa'],
            ['headline' => 'Ambazonian groups announce a lockdown across two Cameroonian regions']] as $overrides) {
            $answer = $this->check($overrides + ['neutrality' => self::NEUTRAL]);
            $this->assertFalse($answer['gates']['G7']['pass']);
            $this->assertStringContainsString('may not file movement stories in any section until the owner switches them on', implode(' ', $answer['gates']['G7']['reasons']));
        }
        // Names that only look alike are not caught ("make" is not MAK; acronyms match in capitals only), but "Biafran" is
        // caught as Biafra and "IPOB-linked" as IPOB.
        $plain = $this->check(['body' => self::BODY."\n\nOfficials said they would make no further comment."]);
        $this->assertTrue($plain['ok'], implode(' | ', $plain['reasons']));
        $this->assertFalse($this->check(['body' => self::BODY."\n\nThe Biafran war ended in 1970."])['gates']['G7']['pass']);
        $this->assertFalse($this->check(['body' => self::BODY."\n\nIPOB-linked leaflets were found."])['gates']['G7']['pass']);
        // Invisible characters cannot hide a name.
        $this->assertFalse($this->check(['body' => self::BODY."\n\nAmba\u{200B}zonia was not discussed."])['gates']['G7']['pass']);
    }

    public function test_once_open_movement_rules_apply_in_every_section(): void
    {
        config(['newsroom_api.sections.owner_switched.autonomist-movements' => true]);
        $this->api('GET', '/status', [], $this->researchSecret)->assertJsonPath('sections.movements_open', true);

        // Naming a watched movement without saying so is refused.
        $unmarked = $this->check($this->namingIpob(['neutrality' => self::NEUTRAL]));
        $this->assertStringContainsString('(it names: IPOB): set "movement": true', implode(' ', $unmarked['gates']['G7']['reasons']));

        // Marked, in Business: the checklist and no editorial (since 2026-12-13 a background claim may rest on one website).
        $marked = $this->check($this->namingIpob(['movement' => true]));
        $this->assertStringNotContainsString('every claim needs corroboration', implode(' ', $marked['gates']['G3']['reasons']));
        $this->assertStringContainsString('needs the full neutrality checklist', implode(' ', $marked['gates']['G7']['reasons']));
        $opinion = $this->check($this->namingIpob(['movement' => true, 'kind' => 'opinion', 'neutrality' => self::NEUTRAL,
            'headline' => 'Editorial: Central Bank of Nigeria raises benchmark rate to 27.5 per cent']));
        $this->assertStringContainsString('writes no editorials about separatist or autonomist movements', implode(' ', $opinion['gates']['G7']['reasons']));

        // A quotation must be in a source's excerpt; one website is enough since the owner's decision of 2026-12-13.
        $sources = $this->validPackage()['sources'];
        $sources[1]['excerpt'] = 'Headline inflation eased to 24.2 percent in November, after the monetary policy committee said rates would rise.';
        $quote = [['text' => 'the monetary policy committee said', 'source_id' => 'S1', 'speaker' => 'The central bank']];
        $claims = $this->validPackage()['claims'];
        $claims[1]['source_ids'] = ['S1', 'S2'];
        $one = $this->check($this->namingIpob(['movement' => true, 'neutrality' => self::NEUTRAL, 'claims' => $claims,
            'quotes' => [['text' => 'raised its benchmark interest rate', 'source_id' => 'S1', 'speaker' => 'The central bank']]]));
        $this->assertStringNotContainsString('the quotation', implode(' ', $one['gates']['G3']['reasons']));
        $inline = $this->check(['body' => self::BODY."\n\nIPOB said it was \"raising its benchmark rate\" too.", 'movement' => true, 'neutrality' => self::NEUTRAL, 'claims' => $claims]);
        $this->assertStringContainsString('appears in no excerpt of a website not run by a movement', implode(' ', $inline['gates']['G3']['reasons']));
        $two = $this->check($this->namingIpob(['movement' => true, 'neutrality' => self::NEUTRAL, 'claims' => $claims, 'sources' => $sources, 'quotes' => $quote]));
        $this->assertTrue($two['gates']['G3']['pass'], implode(' | ', $two['gates']['G3']['reasons']));
    }

    public function test_movement_websites_are_never_sources(): void
    {
        $sources = $this->validPackage()['sources'];
        $sources[1]['url'] = 'https://news.ipobinusa.org/statement';
        // In an ordinary Business story too.
        $answer = $this->check(['sources' => $sources]);
        $this->assertFalse($answer['gates']['G1']['pass']);
        $this->assertStringContainsString('ipobinusa.org is run by a separatist or autonomist movement', implode(' ', $answer['gates']['G1']['reasons']));
    }

    public function test_an_accepted_movement_story_waits_for_a_person_when_review_is_configured(): void
    {
        // Changed on purpose (owner decision of 2026-12-12, "Automatic"): review is no longer the default, so this test
        // switches it on (NEWSROOM_MOVEMENT_HUMAN_REVIEW) and checks it still works; MovementsDeskTest covers the default.
        config(['newsroom_api.sections.owner_switched.autonomist-movements' => true, 'newsroom.independent_approval' => false,
            'newsroom_api.sections.movement_human_review' => true]);
        $claims = $this->validPackage()['claims'];
        $claims[1]['source_ids'] = ['S1', 'S2'];
        $package = $this->namingIpob(['movement' => true, 'neutrality' => self::NEUTRAL, 'claims' => $claims]);
        $check = $this->check($package);
        $this->assertTrue($check['ok'], implode(' | ', $check['reasons']));
        $id = $this->verifiedPackage($package);
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(202);
        $this->assertSame(NewsroomPackage::REVIEW, NewsroomPackage::query()->findOrFail($id)->status);
        $this->assertSame('review', Article::query()->latest('id')->firstOrFail()->status->value);

        // An ordinary story is still published straight away (after the minimum gap between publications).
        $this->travel(5)->minutes();
        $plain = $this->verifiedPackage(['sources' => $this->otherSources('plain'), 'headline' => 'Statistics office reports that price rises slowed again last month']);
        $this->api('POST', '/packages/'.$plain.'/publish', [], $this->publishSecret)->assertOk();
    }

    public function test_the_movement_mark_is_a_boolean_and_absent_or_false_keeps_the_hash(): void
    {
        $plain = $this->check([]);
        $this->assertSame($plain['content_hash'], $this->check(['movement' => false])['content_hash']);
        $this->assertSame($plain['content_hash'], $this->check(['movement' => null])['content_hash']);
        $this->api('POST', '/packages/check', $this->validPackage(['movement' => 'perhaps']), $this->researchSecret)
            ->assertStatus(422)->assertJsonValidationErrors('movement');
    }

    public function test_the_movements_switch_opens_only_on_a_true_value(): void
    {
        $read = function (string $value): bool {
            putenv('NEWSROOM_MOVEMENTS_DESK='.$value);
            $_ENV['NEWSROOM_MOVEMENTS_DESK'] = $_SERVER['NEWSROOM_MOVEMENTS_DESK'] = $value;
            try {
                return (require base_path('config/newsroom_api.php'))['sections']['owner_switched']['autonomist-movements'];
            } finally {
                putenv('NEWSROOM_MOVEMENTS_DESK');
                unset($_ENV['NEWSROOM_MOVEMENTS_DESK'], $_SERVER['NEWSROOM_MOVEMENTS_DESK']);
            }
        };
        foreach (['off', 'no', '0', 'false', 'disabled', 'ture', ''] as $closed) {
            $this->assertFalse($read($closed), 'closed for "'.$closed.'"');
        }
        foreach (['true', '1', 'yes', 'on'] as $open) {
            $this->assertTrue($read($open), 'open for "'.$open.'"');
        }
    }
}
