<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\NewsroomPackage;
use App\Models\Setting;
use App\Services\Newsroom\NewsroomDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The movements desk (owner decisions of 2026-12-12, docs/newsroom/COVERAGE-DECISIONS.md): the owner's switch as a
 * setting (MV-1), movements' own statements as sources that are never linked (MV-2), attributed claims (MV-3), the
 * disclosure line and loaded language (MV-4), automatic publication and the separate daily cap (MV-5).
 * SIMULATION: every source page comes from Http::fake and every DNS answer from a fake resolver.
 */
class MovementsDeskTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const NEUTRAL = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];

    private const STATEMENT_URL = 'https://www.ipob.org/statements/enugu-arrests';

    private const STATEMENT_EXCERPT = 'IPOB said soldiers arrested 12 of its members in Enugu on Monday, and demanded their release.';

    private const ARMY_EXCERPT = 'The army said troops carried out an operation in Enugu on Monday and declined to give further details.';

    private const POLICE_EXCERPT = 'Residents in Enugu reported a heavy military presence on Monday, the police spokesperson said.';

    private const RADIO_EXCERPT = 'The group said its members in Enugu were arrested by soldiers on Monday.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->setUpNewsroom();
        $this->category('autonomist-movements');
        $this->movementWeb();
    }

    /** SIMULATION: every page carries every title and excerpt used here (G1 grounding), as fakeWeb() does. */
    private function movementWeb(): void
    {
        $titles = ['Statement on the Enugu arrests', 'Army confirms Enugu operation', 'Military presence reported in Enugu', 'Radio Biafra bulletin',
            'Biafra Herald news', 'Vanguard report on Enugu', 'Statement on the Enugu arrests - news.ipob.org',
            ...array_column($this->validPackage()['sources'], 'title')];
        $paragraphs = [self::STATEMENT_EXCERPT, self::ARMY_EXCERPT, self::POLICE_EXCERPT, self::RADIO_EXCERPT, 'Biafra Herald', 'Vanguard',
            ...array_column($this->validPackage()['sources'], 'excerpt')];
        $page = '<!doctype html><html><head><title>News</title></head><body><article>'
            .implode('', array_map(fn (string $t) => '<h2>'.e($t).'</h2>', $titles))
            .implode('', array_map(fn (string $p) => '<p>'.e($p).'</p>', $paragraphs)).'</article></body></html>';
        Http::fake(['*' => fn () => Http::response($page, 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);
    }

    private function switchOn(): void
    {
        Setting::put('newsroom.ai_movements_desk', true);
    }

    /** @return array<string, mixed> */
    private function statementSource(array $overrides = []): array
    {
        return array_replace(['id' => 'S1', 'url' => self::STATEMENT_URL, 'outlet' => 'IPOB', 'title' => 'Statement on the Enugu arrests',
            'published_at' => now()->subHours(5)->toIso8601String(), 'excerpt' => self::STATEMENT_EXCERPT,
            'type' => 'movement_statement', 'movement' => 'IPOB'], $overrides);
    }

    private const MOVEMENT_BODY = <<<'TEXT'
The Indigenous People of Biafra (IPOB) said in a statement that soldiers arrested 12 of its members in Enugu on Monday. The group called for the release of those it said were detained.

Troops conducted an operation in the city that day, the army said, without giving more details. A police spokesperson said residents had reported a heavy military presence in parts of the city.

IPOB is proscribed in Nigeria as a terrorist organisation, and the federal government has said it will not negotiate with the group. Its leader is serving a prison sentence after a terrorism conviction, according to court records reported by Nigerian media.

The Naija Mirror could not independently confirm the arrests described in the statement. The army's account did not mention any detentions, and the police did not give a number of people held.

The group has in the past accused security forces of mass arrests in the south-east, and the authorities have rejected such accusations. Rights groups have called on both sides to respect the law and to avoid harm to civilians caught up in the dispute.

The Naija Mirror will update this report if the army, the police or the courts publish further information about the operation.
TEXT;

    /** A movement story built on the movement's own statement: passes every gate while the desk is on. */
    private function movementPackage(array $overrides = []): array
    {
        return array_replace([
            'headline' => 'IPOB says soldiers arrested 12 members in Enugu as army confirms operation',
            'summary' => 'The separatist group said in a statement that 12 of its members were arrested in Enugu, while the army said troops carried out an operation there.',
            'body' => self::MOVEMENT_BODY,
            'section' => 'autonomist-movements',
            'kind' => 'news',
            'event_date' => now()->subHours(6)->toIso8601String(),
            'movement' => true,
            'neutrality' => self::NEUTRAL,
            'sources' => [
                $this->statementSource(),
                ['id' => 'S2', 'url' => 'https://www.premiumtimesng.com/news/army-enugu-operation.html', 'outlet' => 'Premium Times',
                    'title' => 'Army confirms Enugu operation', 'published_at' => now()->subHours(4)->toIso8601String(), 'excerpt' => self::ARMY_EXCERPT],
                ['id' => 'S3', 'url' => 'https://punchng.com/military-presence-enugu/', 'outlet' => 'Punch',
                    'title' => 'Military presence reported in Enugu', 'published_at' => now()->subHours(3)->toIso8601String(), 'excerpt' => self::POLICE_EXCERPT],
            ],
            'claims' => [
                ['id' => 'C1', 'text' => 'IPOB said soldiers arrested 12 of its members in Enugu.', 'consequential' => true, 'source_ids' => ['S1'], 'attributed_to' => 'IPOB'],
                ['id' => 'C2', 'text' => 'The army said troops carried out an operation in Enugu on Monday.', 'consequential' => false, 'source_ids' => ['S2', 'S3']],
            ],
        ], $overrides);
    }

    /** @return array<string, mixed> the /packages/check answer */
    private function check(array $package): array
    {
        return $this->api('POST', '/packages/check', $this->validPackage($package), $this->researchSecret)->assertOk()->json();
    }

    private static function reasons(array $answer, string $gate): string
    {
        return implode(' | ', $answer['gates'][$gate]['reasons'] ?? []);
    }

    // MV-1 ---------------------------------------------------------------------------------------------------------

    public function test_the_switch_is_an_audited_setting_on_the_owner_screen_and_status_reports_it(): void
    {
        $this->api('GET', '/status', [], $this->researchSecret)->assertOk()
            ->assertJsonPath('sections.movements_desk', false)->assertJsonPath('sections.movements_open', false);

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->put(route('admin.newsroom-desk.settings'), ['enabled' => '1', 'movements_desk' => '1', 'daily_limit' => 30, 'gap_seconds' => 0])
            ->assertForbidden();
        $this->assertFalse(app(NewsroomDesk::class)->movementsDesk());

        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->get(route('admin.newsroom-desk.index'))->assertOk()->assertSee('Switch the movements desk on')->assertSee('Movement stories per day');
        $this->put(route('admin.newsroom-desk.settings'), ['enabled' => '1', 'movements_desk' => '1', 'daily_limit' => 30, 'gap_seconds' => 0, 'movement_daily_limit' => 4])
            ->assertRedirect();
        $this->assertTrue(Setting::uncached('newsroom.ai_movements_desk'));
        $this->assertSame(4, app(NewsroomDesk::class)->movementDailyLimit());
        $audit = AuditLog::query()->where('event', 'newsroom.settings_updated')->latest('id')->firstOrFail();
        $this->assertStringContainsString('movements_desk=true', json_encode($audit->context ?? $audit->toArray()));

        $this->api('GET', '/status', [], $this->researchSecret)->assertOk()
            ->assertJsonPath('sections.movements_desk', true)->assertJsonPath('sections.movements_open', true)
            ->assertJsonPath('sections.closed', [])->assertJsonPath('desk.movement_daily_limit', 4)
            ->assertJsonPath('desk.movements_published_today', 0);
        $this->assertTrue($this->check($this->movementPackage())['ok']);

        // Off on the screen: the stored setting wins over the environment default.
        config(['newsroom_api.sections.owner_switched.autonomist-movements' => true]);
        $this->put(route('admin.newsroom-desk.settings'), ['enabled' => '1', 'movements_desk' => '0', 'daily_limit' => 30, 'gap_seconds' => 0])->assertRedirect();
        $this->api('GET', '/status', [], $this->researchSecret)->assertJsonPath('sections.movements_open', false)
            ->assertJsonPath('sections.closed', ['autonomist-movements']);
        $off = $this->check($this->movementPackage());
        $this->assertFalse($off['ok']);
        $this->assertStringContainsString('closed to the automated desk', self::reasons($off, 'G7'));
    }

    public function test_without_a_setting_the_environment_default_applies(): void
    {
        $this->assertFalse($this->check($this->movementPackage())['ok']);
        config(['newsroom_api.sections.owner_switched.autonomist-movements' => true]);
        $answer = $this->check($this->movementPackage());
        $this->assertTrue($answer['ok'], implode(' | ', $answer['reasons']));
    }

    // MV-2 ---------------------------------------------------------------------------------------------------------

    public function test_a_statement_source_is_accepted_only_in_movement_stories_while_the_desk_is_on(): void
    {
        // Off: refused (the story, and the statement source with it).
        $off = $this->check($this->movementPackage());
        $this->assertFalse($off['ok']);
        $this->assertStringContainsString('a movement\'s own statement may be a source only in a movement story while the movements desk is on', self::reasons($off, 'G1'));

        $this->switchOn();
        $ok = $this->check($this->movementPackage());
        $this->assertTrue($ok['ok'], implode(' | ', $ok['reasons']));

        // In an ordinary story (no movement named, not marked), the statement source is refused (G1), as every movement
        // website is (test_g1_still_refuses_movement_websites_outside_movement_stories).
        $sources = $this->validPackage()['sources'];
        $sources[] = $this->statementSource(['id' => 'S3', 'movement' => 'A group']);
        $plain = $this->check(['sources' => $sources]);
        $this->assertFalse($plain['gates']['G1']['pass']);
        $this->assertStringContainsString('only in a movement story', self::reasons($plain, 'G1'));

        // A movement website not marked as a statement is refused, with the way to mark it.
        $package = $this->movementPackage();
        unset($package['sources'][0]['type'], $package['sources'][0]['movement']);
        $unmarked = $this->check($package);
        $this->assertStringContainsString('mark it "type": "movement_statement"', self::reasons($unmarked, 'G1'));

        // A statement must name its movement, in plain text.
        $package = $this->movementPackage();
        unset($package['sources'][0]['movement']);
        $this->assertStringContainsString('names no movement', self::reasons($this->check($package), 'G1'));
        $package = $this->movementPackage();
        $package['sources'][0]['movement'] = 'IPOB https://ipob.org';
        $this->assertFalse($this->check($package)['gates']['G7']['pass']);
        // "movement" belongs to statements only.
        $package = $this->movementPackage();
        $package['sources'][1]['movement'] = 'IPOB';
        $this->assertStringContainsString('only a source of type "movement_statement" names a movement', self::reasons($this->check($package), 'G1'));
    }

    public function test_g1_still_refuses_movement_websites_outside_movement_stories(): void
    {
        $this->switchOn();
        $sources = $this->validPackage()['sources'];
        $sources[1]['url'] = 'https://radiobiafra.co/news/item';
        $answer = $this->check(['sources' => $sources]);
        $this->assertFalse($answer['gates']['G1']['pass']);
        $this->assertStringContainsString('radiobiafra.co is run by a separatist or autonomist movement', self::reasons($answer, 'G1'));
    }

    public function test_a_statement_source_is_never_linked_to_readers(): void
    {
        $this->switchOn();
        $id = $this->verifiedPackage($this->movementPackage());
        $articleId = (int) $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');
        $article = Article::query()->findOrFail($articleId);
        $this->assertSame('published', $article->status->value);

        // The address is kept on the server for audit and verification ...
        $record = $article->sourceRecords()->where('source_type', 'movement_statement')->firstOrFail();
        $this->assertSame(self::STATEMENT_URL, $record->url);
        $this->assertSame('IPOB', $record->publisher);

        // ... but readers get plain text: no link, no address, anywhere public.
        $page = $this->get($article->url())->assertOk()->assertSee('Statement by IPOB (not linked)')
            ->assertSee('<a href="https://www.premiumtimesng.com/news/army-enugu-operation.html"', false);
        foreach (['ipob.org', 'ipob.org/statements'] as $needle) {
            $this->assertStringNotContainsString($needle, $page->getContent());
            $this->assertStringNotContainsString($needle, $this->get(route('feed'))->getContent());
            $this->assertStringNotContainsString($needle, $this->get('/sitemap.xml')->getContent());
            $this->assertStringNotContainsString($needle, $this->get(route('sitemap.news'))->getContent());
            $this->assertStringNotContainsString($needle, $this->get(route('sitemap.shard', 'pages'))->getContent());
            $this->assertStringNotContainsString($needle, $this->getJson('/api/v1/articles/'.$article->slug)->getContent());
        }
        // JSON-LD is part of the page (checked above); it lists no sources at all.
        $this->assertMatchesRegularExpression('/application\/ld\+json/', $page->getContent());

        // A source a person adds on a movement website is shown the same way.
        $article->sourceRecords()->create(['title' => 'Another statement', 'url' => 'https://ipobinusa.org/x', 'publisher' => 'IPOB USA', 'source_type' => 'media', 'position' => 9]);
        app(\App\Services\ContentCache::class)->bump();
        $this->assertStringNotContainsString('ipobinusa.org', $this->get($article->url())->getContent());
    }

    public function test_the_body_may_not_link_or_name_the_address_of_a_movement_website(): void
    {
        $this->switchOn();
        $linked = $this->check($this->movementPackage(['body' => self::MOVEMENT_BODY."\n\nRead the [statement](".self::STATEMENT_URL.').']));
        $this->assertFalse($linked['gates']['G7']['pass']);
        $this->assertStringContainsString('never linked', self::reasons($linked, 'G7'));

        $named = $this->check($this->movementPackage(['body' => self::MOVEMENT_BODY."\n\nThe statement was posted on ipob.org on Monday."]));
        $this->assertFalse($named['gates']['G7']['pass']);
        $this->assertStringContainsString('names the address of a movement\'s own website', self::reasons($named, 'G7'));
    }

    // MV-3 ---------------------------------------------------------------------------------------------------------

    public function test_an_attributed_claim_rests_on_the_statement_and_other_claims_need_two_independent_websites(): void
    {
        $this->switchOn();
        $this->assertTrue($this->check($this->movementPackage())['gates']['G3']['pass']);

        // Not attributed: the statement does not count, one independent website is not enough.
        $claims = $this->movementPackage()['claims'];
        unset($claims[0]['attributed_to']);
        $claims[0]['source_ids'] = ['S1', 'S2'];
        $answer = $this->check($this->movementPackage(['claims' => $claims]));
        $this->assertStringContainsString('claim C1 is backed by 1 independent website(s) that are not run by a movement', self::reasons($answer, 'G3'));

        // Attributed, but the claim itself does not say who claims it.
        $claims = $this->movementPackage()['claims'];
        $claims[0]['text'] = 'Soldiers arrested 12 of its members in Enugu.';
        $this->assertStringContainsString('claim C1 is attributed to IPOB, so its text must say so', self::reasons($this->check($this->movementPackage(['claims' => $claims])), 'G3'));

        // Attributed to a movement whose statement is not cited.
        $claims = $this->movementPackage()['claims'];
        $claims[0]['attributed_to'] = 'MASSOB';
        $this->assertStringContainsString('cites no statement by MASSOB', self::reasons($this->check($this->movementPackage(['claims' => $claims])), 'G3'));

        // attributed_to outside a movement story.
        $plainClaims = $this->validPackage()['claims'];
        $plainClaims[0]['attributed_to'] = 'Central Bank';
        $this->assertStringContainsString('only in movement stories', self::reasons($this->check(['claims' => $plainClaims]), 'G3'));
    }

    public function test_reader_text_must_frame_an_attributed_claim_as_the_movement_s_claim(): void
    {
        $this->switchOn();
        $body = str_replace('The Indigenous People of Biafra (IPOB) said in a statement that soldiers arrested 12 of its members in Enugu on Monday.',
            'Soldiers arrested 12 members of the Indigenous People of Biafra (IPOB) in Enugu on Monday.', self::MOVEMENT_BODY);
        $answer = $this->check($this->movementPackage(['body' => $body]));
        $this->assertFalse($answer['gates']['G3']['pass']);
        $this->assertStringContainsString('states the claim C1 of IPOB without attributing it', self::reasons($answer, 'G3'));

        $headline = $this->check($this->movementPackage(['headline' => 'Soldiers arrest 12 IPOB members during an operation in Enugu']));
        $this->assertFalse($headline['gates']['G3']['pass']);
        $this->assertStringContainsString('the headline of a movement story that carries a movement\'s claim must attribute it', self::reasons($headline, 'G3'));
    }

    // MV-4 ---------------------------------------------------------------------------------------------------------

    public function test_a_story_resting_only_on_movement_sources_must_say_it_could_not_confirm(): void
    {
        $this->switchOn();
        $sources = [$this->statementSource(),
            $this->statementSource(['id' => 'S2', 'url' => 'https://radiobiafra.co/bulletin/enugu', 'outlet' => 'Radio Biafra', 'title' => 'Radio Biafra bulletin', 'excerpt' => self::RADIO_EXCERPT])];
        $claims = [['id' => 'C1', 'text' => 'IPOB said soldiers arrested 12 of its members in Enugu.', 'consequential' => true, 'source_ids' => ['S1', 'S2'], 'attributed_to' => 'IPOB']];
        $body = str_replace('The Naija Mirror could not independently confirm the arrests described in the statement. ', '', self::MOVEMENT_BODY);
        $summary = 'The separatist group said in a statement that 12 of its members were arrested in Enugu; the army has given no details.';

        $without = $this->check($this->movementPackage(['sources' => $sources, 'claims' => $claims, 'body' => $body, 'summary' => $summary]));
        $this->assertFalse($without['gates']['G3']['pass']);
        $this->assertStringContainsString('could not independently confirm', self::reasons($without, 'G3'));

        $with = $this->check($this->movementPackage(['sources' => $sources, 'claims' => $claims, 'summary' => $summary]));
        $this->assertTrue($with['gates']['G3']['pass'], self::reasons($with, 'G3'));
    }

    public function test_loaded_or_celebratory_words_in_the_desk_s_voice_are_refused(): void
    {
        $this->switchOn();
        $loaded = $this->check($this->movementPackage(['body' => self::MOVEMENT_BODY."\n\nThe heroic freedom fighters have kept up their struggle."]));
        $this->assertFalse($loaded['gates']['G7']['pass']);
        $this->assertStringContainsString('loaded or celebratory words in the desk\'s own voice', self::reasons($loaded, 'G7'));

        // Attributed, the same words are reporting.
        $attributed = $this->check($this->movementPackage(['body' => self::MOVEMENT_BODY."\n\nThe group described its detained members as heroes, the statement said."]));
        $this->assertTrue($attributed['gates']['G7']['pass'], self::reasons($attributed, 'G7'));
        // Inside a movement's watched name ("Bakassi Freedom Fighters") the words are a name.
        $name = $this->check($this->movementPackage(['body' => self::MOVEMENT_BODY."\n\nThe Bakassi Freedom Fighters were not mentioned in the report."]));
        $this->assertTrue($name['gates']['G7']['pass'], self::reasons($name, 'G7'));
    }

    // MV-5 ---------------------------------------------------------------------------------------------------------

    public function test_a_passing_movement_story_publishes_automatically_unless_review_is_configured(): void
    {
        // Review round 1, finding 15: a fixed midday, so the 5-minute step below never crosses midnight.
        $this->travelTo(now()->setTime(12, 0));
        $this->switchOn();
        $this->assertFalse((bool) config('newsroom_api.sections.movement_human_review'), 'the owner decided: automatic');
        $id = $this->verifiedPackage($this->movementPackage());
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk();
        $this->assertSame(NewsroomPackage::PUBLISHED, NewsroomPackage::query()->findOrFail($id)->status);

        config(['newsroom_api.sections.movement_human_review' => true]);
        $this->travel(5)->minutes();
        $claims = $this->movementPackage()['claims'];
        $second = $this->verifiedPackage($this->movementPackage([
            'headline' => 'IPOB says detained members in Enugu were moved to Abuja, a claim the army has not confirmed',
            'sources' => array_map(fn (array $s) => ['url' => $s['url'].'?v=2'] + $s, $this->movementPackage()['sources']),
            'claims' => $claims,
        ]));
        $this->api('POST', '/packages/'.$second.'/publish', [], $this->publishSecret)->assertStatus(202);
        $this->assertSame(NewsroomPackage::REVIEW, NewsroomPackage::query()->findOrFail($second)->status);
    }

    public function test_movement_stories_have_their_own_daily_cap(): void
    {
        // Review round 1, findings 10 and 15: a fixed midday, so the 5-minute step below never crosses midnight.
        $this->travelTo(now()->setTime(12, 0));
        $this->switchOn();
        app(NewsroomDesk::class)->put('movement_daily_limit', 1);
        $this->assertSame(6, (int) config('newsroom_api.sections.movement_daily_limit'), 'default cap');

        $first = $this->verifiedPackage($this->movementPackage());
        $this->api('POST', '/packages/'.$first.'/publish', [], $this->publishSecret)->assertOk();
        $this->travel(5)->minutes();

        $second = $this->verifiedPackage($this->movementPackage([
            'headline' => 'IPOB says detained members in Enugu were moved to Abuja, a claim the army has not confirmed',
            'sources' => array_map(fn (array $s) => ['url' => $s['url'].'?v=2'] + $s, $this->movementPackage()['sources']),
        ]));
        $held = $this->api('POST', '/packages/'.$second.'/publish', [], $this->publishSecret);
        $this->assertSame(NewsroomPackage::HELD, NewsroomPackage::query()->findOrFail($second)->status, $held->getContent());
        $this->assertSame('movement_daily_limit', $held->json('error.code') ?? $held->json('block.code') ?? $held->json('code'));
        $this->api('GET', '/status', [], $this->researchSecret)->assertJsonPath('desk.movements_published_today', 1)
            ->assertJsonPath('desk.movements_remaining_today', 0);

        // An ordinary story still publishes.
        $plain = $this->verifiedPackage(['sources' => $this->otherSources('plain'), 'headline' => 'Statistics office reports that price rises slowed again last month']);
        $this->api('POST', '/packages/'.$plain.'/publish', [], $this->publishSecret)->assertOk();
    }

    public function test_the_new_fields_are_optional_and_keep_existing_hashes(): void
    {
        $plain = $this->check([]);
        $claims = $this->validPackage()['claims'];
        $claims[0]['attributed_to'] = null;
        $sources = $this->validPackage()['sources'];
        $sources[0]['movement'] = null;
        $this->assertSame($plain['content_hash'], $this->check(['claims' => $claims, 'sources' => $sources])['content_hash']);
    }

    // Review round 1 (2026-12-12) --------------------------------------------------------------------------------------

    /** F0: a movement story may rest on one statement alone, with the disclosure, attributed claims and headline. */
    public function test_f0_a_story_on_a_single_movement_statement_passes_only_with_the_disclosure(): void
    {
        $this->switchOn();
        $single = ['sources' => [$this->statementSource()], 'claims' => [$this->movementPackage()['claims'][0]]];
        $ok = $this->check($this->movementPackage($single));
        $this->assertTrue($ok['ok'], implode(' | ', $ok['reasons']));

        $body = str_replace('The Naija Mirror could not independently confirm the arrests described in the statement. ', '', self::MOVEMENT_BODY);
        $without = $this->check($this->movementPackage($single + ['body' => $body]));
        $this->assertFalse($without['ok']);
        $this->assertStringContainsString('distinct website(s); at least 2 are needed', self::reasons($without, 'G1'));
        $this->assertStringContainsString('could not independently confirm', self::reasons($without, 'G3'));

        // The headline must attribute, and a claim from the statement must be attributed.
        $headline = $this->check($this->movementPackage($single + ['headline' => 'Soldiers arrested 12 members in Enugu during an operation on Monday']));
        $this->assertStringContainsString('distinct website(s)', self::reasons($headline, 'G1'));
        $unattributed = $this->check($this->movementPackage(['sources' => [$this->statementSource()],
            'claims' => [['id' => 'C1', 'text' => 'Soldiers arrested 12 members in Enugu.', 'consequential' => true, 'source_ids' => ['S1']]]]));
        $this->assertStringContainsString('distinct website(s)', self::reasons($unattributed, 'G1'));
        $this->assertFalse($unattributed['gates']['G3']['pass']);
    }

    /** Finding 1 and 13: a statement on the movement's own website taints that website; a reprint on an outlet does not. */
    public function test_r1_sources_on_a_statement_s_website_follow_the_movement_rules_but_a_reprinting_outlet_does_not(): void
    {
        $this->switchOn();
        $herald = $this->statementSource(['url' => 'https://biafraherald.com/statement-1', 'outlet' => 'Biafra Herald', 'title' => 'Biafra Herald news', 'excerpt' => 'Biafra Herald']);
        $sibling = ['id' => 'S4', 'url' => 'https://biafraherald.com/news-2', 'outlet' => 'Biafra Herald', 'title' => 'Biafra Herald news',
            'published_at' => now()->subHours(2)->toIso8601String(), 'excerpt' => 'Biafra Herald'];
        $package = $this->movementPackage();
        $package['sources'][0] = $herald;
        $package['sources'][] = $sibling;
        $package['body'] = self::MOVEMENT_BODY."\n\nSources: [Biafra Herald](https://biafraherald.com/news-2), [Premium Times](https://www.premiumtimesng.com/news/army-enugu-operation.html)";
        $answer = $this->check($package);
        $this->assertStringContainsString('source S4 is on the same website as a movement\'s own statement', self::reasons($answer, 'G1'));
        $this->assertStringContainsString('never linked', self::reasons($answer, 'G7'));
        $this->assertStringContainsString('biafraherald.com', self::reasons($answer, 'G7'));

        // A statement republished by an independent outlet: the outlet's other report stays an ordinary, linked source.
        $reprint = $this->statementSource(['url' => 'https://www.vanguardngr.com/2026/12/ipob-statement-enugu/', 'outlet' => 'Vanguard', 'title' => 'Vanguard report on Enugu']);
        $report = ['id' => 'S4', 'url' => 'https://www.vanguardngr.com/2026/12/army-enugu/', 'outlet' => 'Vanguard', 'title' => 'Vanguard report on Enugu',
            'published_at' => now()->subHours(2)->toIso8601String(), 'excerpt' => self::ARMY_EXCERPT];
        $package = $this->movementPackage();
        $package['sources'][0] = $reprint;
        $package['sources'][] = $report;
        $package['body'] = self::MOVEMENT_BODY."\n\nSources: [Vanguard](https://www.vanguardngr.com/2026/12/army-enugu/), [Premium Times](https://www.premiumtimesng.com/news/army-enugu-operation.html)";
        $ok = $this->check($package);
        $this->assertTrue($ok['ok'], implode(' | ', $ok['reasons']));

        $id = $this->verifiedPackage($package);
        $articleId = (int) $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');
        $article = Article::query()->findOrFail($articleId);
        $this->assertFalse($article->sourceRecords()->where('source_type', 'movement_statement')->firstOrFail()->on_movement_site);
        $page = $this->get($article->url())->assertOk()->assertSee('Statement by IPOB (not linked)')
            ->assertSee('<a href="https://www.vanguardngr.com/2026/12/army-enugu/"', false);
        $this->assertStringNotContainsString('ipob-statement-enugu', $page->getContent());

        // On the page, a source on the website of a statement that sits on the movement's own site is plain text.
        $article->sourceRecords()->create(['title' => 'Herald statement', 'url' => 'https://biafraherald.com/statement-1', 'publisher' => 'IPOB',
            'source_type' => 'movement_statement', 'on_movement_site' => true, 'position' => 8]);
        $article->sourceRecords()->create(['title' => 'Herald news item', 'url' => 'https://biafraherald.com/news-2', 'publisher' => 'Biafra Herald', 'source_type' => 'media', 'position' => 9]);
        app(\App\Services\ContentCache::class)->bump();
        $this->get($article->url())->assertOk()->assertSee('Herald news item')->assertDontSee('biafraherald.com', false)
            ->assertSee('<a href="https://www.vanguardngr.com/2026/12/army-enugu/"', false);
    }

    /** Findings 2, 3, 9 and 14: movement addresses through subdomains, escapes, entities, source titles and names. */
    public function test_r1_movement_addresses_are_found_in_every_form_and_every_shown_text(): void
    {
        $this->switchOn();
        foreach (['Visit news.ipob.org for the text.', 'MASSOB posts on massob.biafranet.com regularly.', 'The text is on ipob\.org today.', 'The text is on ipob&#46;org today.'] as $line) {
            $answer = $this->check($this->movementPackage(['body' => self::MOVEMENT_BODY."\n\n".$line]));
            $this->assertStringContainsString('names the address of a movement\'s own website', self::reasons($answer, 'G7'), $line);
        }
        $package = $this->movementPackage();
        $package['sources'][0]['title'] = 'Statement on the Enugu arrests - news.ipob.org';
        $this->assertStringContainsString('source S1 title names the address', self::reasons($this->check($package), 'G7'));
        $package = $this->movementPackage();
        $package['sources'][0]['movement'] = 'IPOB (radiobiafra.co)';
        $this->assertStringContainsString('source S1 movement names the address', self::reasons($this->check($package), 'G7'));
        $package = $this->movementPackage();
        $package['sources'][1]['title'] = 'Army confirms Enugu operation, statement on ipob.org';
        $this->assertStringContainsString('source S2 title names the address', self::reasons($this->check($package), 'G7'));
    }

    /** Finding 4: correction notes on a story may not name a movement's address. */
    public function test_r1_a_correction_note_may_not_name_a_movement_address(): void
    {
        $this->switchOn();
        $id = $this->verifiedPackage($this->movementPackage());
        $articleId = (int) $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');
        $this->api('POST', '/stories/'.$articleId.'/corrections', ['type' => 'clarification', 'note' => 'The statement was first published at https://news.ipob.org/press/12 on Monday.'], $this->publishSecret)
            ->assertStatus(422)->assertJsonValidationErrors('note');
        $this->api('POST', '/stories/'.$articleId.'/corrections', ['type' => 'clarification', 'note' => 'The statement was first published on Monday, not Sunday.'], $this->publishSecret)
            ->assertCreated();
    }

    /** Findings 5 and 7: attribution names the movement with a true attribution verb; the disclosure is not a claim. */
    public function test_r1_attribution_is_tied_to_the_movement(): void
    {
        $this->switchOn();
        $body = str_replace('The Indigenous People of Biafra (IPOB) said in a statement that soldiers arrested 12 of its members in Enugu on Monday.',
            'Soldiers arrested 12 of its members in Enugu on Monday as the governor announced a curfew, IPOB members urged calm.', self::MOVEMENT_BODY);
        $this->assertStringContainsString('without attributing it', self::reasons($this->check($this->movementPackage(['body' => $body])), 'G3'));
        $headline = $this->check($this->movementPackage(['headline' => 'Soldiers arrested 12 members in Enugu, governor urges calm amid army operation']));
        $this->assertStringContainsString('must attribute it to the movement', self::reasons($headline, 'G3'));
        // "IPOB: ..." and "<movement> says ..." headlines attribute.
        $colon = $this->check($this->movementPackage(['headline' => 'IPOB: soldiers arrested 12 of its members in Enugu as army confirms operation']));
        $this->assertTrue($colon['gates']['G3']['pass'], self::reasons($colon, 'G3'));
        // Back-reference after a sentence that names it, and the disclosure line written with the claim's words.
        $body = str_replace('The group called for the release of those it said were detained.',
            'The group said soldiers arrested 12 of its members in Enugu, and called for their release. The Naija Mirror could not independently confirm that soldiers arrested 12 of its members in Enugu.', self::MOVEMENT_BODY);
        $ok = $this->check($this->movementPackage(['body' => $body]));
        $this->assertTrue($ok['gates']['G3']['pass'], self::reasons($ok, 'G3'));
    }

    /** Finding 6: a statement's words count as quoted only when the story gives them to the movement. */
    public function test_r1_a_statement_quotation_rests_on_the_statement_only_as_the_movement_s_words(): void
    {
        $this->switchOn();
        $quote = 'soldiers arrested 12 of its members in Enugu';
        $wrong = $this->check($this->movementPackage([
            'quotes' => [['text' => $quote, 'source_id' => 'S1', 'speaker' => 'Army commander']],
            'body' => self::MOVEMENT_BODY."\n\nAn army commander told reporters \"".$quote.'", according to the statement.',
        ]));
        $this->assertStringContainsString('the quotation "'.$quote.'"', self::reasons($wrong, 'G3'));
        $right = $this->check($this->movementPackage([
            'quotes' => [['text' => $quote, 'source_id' => 'S1', 'speaker' => 'IPOB']],
            'body' => self::MOVEMENT_BODY."\n\nIPOB said \"".$quote.'" and gave no names.',
        ]));
        $this->assertStringNotContainsString('the quotation', self::reasons($right, 'G3'));
    }

    /** Finding 8: a statement is by a movement the desk covers. */
    public function test_r1_a_statement_must_name_a_watched_movement(): void
    {
        $this->switchOn();
        $package = $this->movementPackage();
        $package['sources'][0]['movement'] = 'Nigerian Army';
        $this->assertStringContainsString('is not a movement the desk covers', self::reasons($this->check($package), 'G1'));
        $package['sources'][0]['movement'] = 'Indigenous People of Biafra';
        $this->assertStringNotContainsString('is not a movement the desk covers', self::reasons($this->check($package), 'G1'));
    }
}
