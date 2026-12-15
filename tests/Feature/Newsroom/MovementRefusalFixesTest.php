<?php

namespace Tests\Feature\Newsroom;

use App\Models\Setting;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\Fetch\FetchException;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Services\Newsroom\MovementChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Fixes for the movement stories refused on 2026-12-13 (newsroom run log of that day): wrong refusals of the server,
 * never a weaker check that a claim matches its source.
 *  - a credited name in a script without capital letters (Arabic, Amharic, Tigrinya) is a named party; general labels in
 *    English, French and Arabic are still refused;
 *  - "The Collective of ... (CODESA) said", "the commission said", "the outlet said", "IANS reported that BRG
 *    additionally claimed" attribute the claim; a critic, a relative clause or no attribution still does not;
 *  - "English name (name in its own script)" credits a party a source names only in its own script;
 *  - a place the site does not cover is left out of `countries` with a warning instead of refusing the story;
 *  - a 429 Too Many Requests answer is asked again politely, and G1 fetches each address once.
 * SIMULATION: every source page comes from Http::fake and every DNS answer from a fake resolver.
 */
class MovementRefusalFixesTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->setUpNewsroom();
    }

    private static function namedParty(string $name): bool
    {
        return (new \ReflectionMethod(EditorialGates::class, 'isNamedParty'))->invoke(null, $name);
    }

    public function test_names_in_scripts_without_capital_letters_are_named_parties(): void
    {
        foreach (['تحالف السودان التأسيسي', 'راديو دبنقا', 'جبهة البوليساريو', 'የትግራይ ሕዝቦች ነጻነት ግንባር', 'ህዝባዊ ወያነ ሓርነት ትግራይ', 'IPOB', 'Imo Trumpeta',
            'Amnesty International', 'the Anambra State Police Command', 'Darfur24'] as $name) {
            $this->assertTrue(self::namedParty($name), $name);
        }
    }

    public function test_general_labels_stay_refused_in_english_french_and_arabic(): void
    {
        foreach (['residents', 'the committee', 'Police', 'local officials', 'Security sources', 'Les habitants', 'des témoins', "l'armée",
            'Sources sécuritaires', 'les autorités locales', 'مصادر محلية', 'السكان', 'شهود عيان', 'الشرطة', 'مصادر أمنية', 'الجيش', 'مسؤولون في الحكومة'] as $label) {
            $this->assertFalse(self::namedParty($label), $label);
        }
    }

    public function test_an_arabic_name_is_accepted_end_to_end_when_the_source_carries_it(): void
    {
        $name = 'تحالف السودان التأسيسي';
        $excerpt = 'قال '.$name.' إن الطائرات المسيرة قتلت 24 مدنيا في جنوب دارفور.';
        $this->fakeWeb(['*' => fn () => Http::response($this->sourcePage($excerpt, ...array_column($this->validPackage()['sources'], 'excerpt')), 200, ['Content-Type' => 'text/html'])]);
        $sources = $this->validPackage()['sources'];
        $sources[0]['excerpt'] = $excerpt;
        $story = $this->validPackage([
            'section' => 'igbo',
            'headline' => 'Sudan Founding Alliance says drone strikes killed 24 civilians in South Darfur',
            'summary' => 'The alliance said drone strikes killed 24 civilians; separate official data showed inflation easing to 24.2 percent in November.',
            'body' => 'The Sudan Founding Alliance ('.$name.') said drone strikes killed 24 civilians in South Darfur. The Naija Mirror could not independently confirm the report.'
                ."\n\nHeadline inflation eased to 24.2 percent in November, the statistics office reported.",
            'sources' => $sources,
            'claims' => [
                ['id' => 'C1', 'text' => 'The Sudan Founding Alliance said drone strikes killed 24 civilians in South Darfur.', 'consequential' => true, 'source_ids' => ['S1'],
                    'attributed_to' => 'Sudan Founding Alliance ('.$name.')'],
                ['id' => 'C2', 'text' => 'Headline inflation eased to 24.2 percent in November.', 'consequential' => false, 'source_ids' => ['S2']],
            ],
        ]);
        $answer = $this->api('POST', '/packages/check', $story, $this->researchSecret)->assertOk()->json();
        $this->assertTrue($answer['gates']['G3']['pass'], implode(' | ', $answer['gates']['G3']['reasons']));

        // The bare Arabic name, credited the same way, is a named party too.
        $story['claims'][0]['attributed_to'] = $name;
        $story['claims'][0]['text'] = $name.' (the Sudan Founding Alliance) said drone strikes killed 24 civilians in South Darfur.';
        $answer = $this->api('POST', '/packages/check', $story, $this->researchSecret)->assertOk()->json();
        $this->assertStringNotContainsString('not a named party', implode(' | ', $answer['gates']['G3']['reasons']));

        // Still never credited to a name the source does not carry.
        $story['claims'][0]['attributed_to'] = 'Sudan Founding Alliance (حركة تحرير السودان)';
        $answer = $this->api('POST', '/packages/check', $story, $this->researchSecret)->assertOk()->json();
        $this->assertStringContainsString('names it in its excerpt', implode(' | ', $answer['gates']['G3']['reasons']));
    }

    public function test_a_translated_name_is_split_only_across_two_scripts(): void
    {
        $this->assertSame(['Sudan Founding Alliance', 'تحالف السودان التأسيسي'], MovementChecks::translatedName('Sudan Founding Alliance (تحالف السودان التأسيسي)'));
        $this->assertSame(['ጃዋር መሐመድ', 'Jawar Mohammed'], MovementChecks::translatedName('ጃዋር መሐመድ (Jawar Mohammed)'));
        $this->assertSame([], MovementChecks::translatedName('IPOB (Amnesty International)'));
        $this->assertSame(['Indigenous People of Biafra', 'IPOB'], MovementChecks::translatedName('Indigenous People of Biafra (IPOB)'));
        $this->assertSame(['Sudanese Relief and Rehabilitation Agency', 'SRRA'], MovementChecks::translatedName('Sudanese Relief and Rehabilitation Agency (SRRA)'));
        $this->assertSame([], MovementChecks::translatedName('Sudanese Relief and Rehabilitation Agency (IPOB)'));
        $this->assertTrue(MovementChecks::attributesTo('The SRRA said humanitarian organisations should follow their own recruitment policies.', 'Sudanese Relief and Rehabilitation Agency (SRRA)'));
        $this->assertFalse(MovementChecks::sameMovement('Amnesty International', 'IPOB (Amnesty International)'));
    }

    public function test_a_full_name_with_the_credited_acronym_in_brackets_attributes(): void
    {
        $this->assertTrue(MovementChecks::attributesTo('The Collective of Sahrawi Human Rights Defenders in Western Sahara (CODESA) said on 11 December that the United Nations should act.', 'CODESA'));
        $this->assertTrue(MovementChecks::attributesTo('The Sahrawi National Human Rights Commission (CONASADH) said on 12 December that prisoners face repression.', 'CONASADH'));
        $this->assertTrue(MovementChecks::attributesTo('On Monday, the Indigenous People of Biafra (IPOB) claimed soldiers arrested 12 members.', 'IPOB'));

        // A critic, an object or no attribution verb is not the movement speaking.
        $this->assertFalse(MovementChecks::attributesTo('Critics of the Indigenous People of Biafra (IPOB) said the group lies.', 'IPOB'));
        $this->assertFalse(MovementChecks::attributesTo('Soldiers arrested members of the Indigenous People of Biafra (IPOB) said to number 12.', 'IPOB'));
        $this->assertFalse(MovementChecks::attributesTo('The Indigenous People of Biafra (IPOB) members were arrested on Monday.', 'IPOB'));
    }

    public function test_a_named_outlet_or_body_may_be_referred_back_to(): void
    {
        foreach (['The commission also said the fate of more than 400 missing Sahrawis must be disclosed.', 'The outlet said it had found no official announcement.',
            'The newspaper reported that the military returned 11.23 acres.', 'The alliance said the army carried out the strikes.',
            'The rights group said the designation was made in 2021.'] as $sentence) {
            $this->assertTrue(MovementChecks::attributesTo($sentence, 'Tamil Guardian', true), $sentence);
            $this->assertFalse(MovementChecks::attributesTo($sentence, 'Tamil Guardian', false), $sentence.' (nothing named before)');
        }

        // In a text: the back-reference counts only after a sentence that named the party.
        $claim = 'The Tamil Guardian said it had found no official announcement confirming the release.';
        $named = 'The Tamil Guardian reported a protest in Jaffna on Saturday. The outlet said it had found no official announcement confirming the release.';
        $this->assertSame([], MovementChecks::unattributedSentences($claim, 'Tamil Guardian', $named));
        $unnamed = 'Landowners protested in Jaffna on Saturday. The outlet said it had found no official announcement confirming the release.';
        $this->assertNotSame([], MovementChecks::unattributedSentences($claim, 'Tamil Guardian', $unnamed));
    }

    public function test_a_claim_reported_by_another_outlet_is_attributed_to_its_speaker(): void
    {
        $this->assertTrue(MovementChecks::attributesTo('IANS reported that BRG additionally claimed an attack on a checkpost at Gori.', 'BRG'));
        $this->assertTrue(MovementChecks::attributesTo('The Rio Times reported that Hespress, another Moroccan news site, also reported on 11 December 2026 that 11 observers had left.', 'Hespress'));
        $this->assertTrue(MovementChecks::attributesTo('The Rio Times also said Hespress reported that the withdrawal would follow.', 'Hespress'));
        $this->assertFalse(MovementChecks::attributesTo('The army accused IPOB said to be behind the attack.', 'IPOB'));
        $this->assertTrue(MovementChecks::attributesTo('The SPLM-North-affiliated SRRA said in a decision dated 10 December that it withdrew the guidelines.', 'SRRA'));
        $this->assertTrue(MovementChecks::attributesTo('The Iran-backed Houthi movement said it fired a missile.', 'Houthi movement'));
        $this->assertFalse(MovementChecks::attributesTo('Anti-IPOB activists said the group lied.', 'IPOB'));
        $this->assertFalse(MovementChecks::attributesTo('Soldiers attacked IPOB claimed camps.', 'IPOB'));

        // A relative "that" does not make the movement the speaker of the sentence's claim.
        $this->assertFalse(MovementChecks::attributesTo('The video that IPOB posted shows soldiers beating a man.', 'IPOB'));
        $this->assertFalse(MovementChecks::attributesTo('Soldiers raided the camp that BRG claimed as its base.', 'BRG'));
    }

    public function test_an_organisation_s_own_website_may_carry_its_claim(): void
    {
        $own = (new \ReflectionMethod(EditorialGates::class, 'isOwnWebsite'));
        $gates = app(EditorialGates::class);
        $this->assertTrue($own->invoke($gates, 'MENA Rights Group', 'https://menarights.org/en/articles/algeria'));
        $this->assertTrue($own->invoke($gates, 'Amnesty International', 'https://www.amnesty.org/en/latest/news/'));
        $this->assertFalse($own->invoke($gates, 'Amnesty International', 'https://www.premiumtimesng.com/news/amnesty.html'));
        $this->assertFalse($own->invoke($gates, 'Rights Group', 'https://menarights.org/en/articles/algeria'));
    }

    public function test_a_place_the_site_does_not_cover_is_left_out_with_a_warning(): void
    {
        $this->fakeWeb();
        $with = $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['algeria', 'england']]), $this->researchSecret)->assertOk()->json();
        $this->assertTrue($with['ok'], implode(' | ', $with['reasons']));
        $this->assertCount(1, $with['warnings']);
        $this->assertStringContainsString('"england" is not a place the site covers', $with['warnings'][0]);
        $only = $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['algeria']]), $this->researchSecret)->assertOk()->json();
        $this->assertSame($only['content_hash'], $with['content_hash']);
        $this->assertSame([], $only['warnings']);

        // Spelling is normalised; a story about uncovered places only is tagged with none, as without the field.
        $spelled = $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['Western Sahara', 'morocco']]), $this->researchSecret)->assertOk()->json();
        $slugs = $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['western-sahara', 'morocco']]), $this->researchSecret)->assertOk()->json();
        $this->assertSame($slugs['content_hash'], $spelled['content_hash']);
        $none = $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['catalonia']]), $this->researchSecret)->assertOk()->json();
        $plain = $this->api('POST', '/packages/check', $this->validPackage(), $this->researchSecret)->assertOk()->json();
        $this->assertSame($plain['content_hash'], $none['content_hash']);

        // The submission answers the same warning; other shape errors are still refused.
        $submitted = $this->api('POST', '/packages', $this->validPackage(['countries' => ['algeria', 'england']]), $this->researchSecret)->assertCreated();
        $this->assertStringContainsString('england', (string) $submitted->json('warnings.0'));
        $this->api('POST', '/packages/check', $this->validPackage(['countries' => ['algeria', 'algeria']]), $this->researchSecret)->assertStatus(422);
        $this->api('POST', '/packages/check', $this->validPackage(['countries' => [12]]), $this->researchSecret)->assertStatus(422);
    }

    public function test_g1_fetches_each_address_once(): void
    {
        $this->fakeWeb();
        $sources = $this->validPackage()['sources'];
        $sources[] = array_replace($sources[0], ['id' => 'S3', 'excerpt' => 'The Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday']);
        $answer = $this->api('POST', '/packages/check', $this->validPackage(['sources' => $sources]), $this->researchSecret)->assertOk()->json();
        $this->assertSame(['S1' => 'found', 'S2' => 'found', 'S3' => 'found'], $answer['gates']['G1']['grounding']);
        Http::assertSentCount(2);
    }

    /** @var list<float> the waits a polite fetcher made (politeFetcher()) */
    private array $waits = [];

    private function politeFetcher(): SafeFetcher
    {
        $this->waits = [];

        return new SafeFetcher(fn () => ['93.184.216.34'], null, function (float $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    public function test_a_429_answer_is_asked_again_after_a_polite_wait(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('slow down', 429)
            ->push('<p>ok</p>', 200, ['Content-Type' => 'text/html'])]);
        $fetcher = $this->politeFetcher();
        $this->assertStringContainsString('ok', $fetcher->get('https://www.dabangasudan.org/ar/all-news/article/x')->body);
        $this->assertSame([2.0], $this->waits);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->hasHeader('User-Agent', SafeFetcher::USER_AGENT));
    }

    public function test_the_site_s_retry_after_is_respected_within_limits_and_then_429_is_reported(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('slow down', 429, ['Retry-After' => '3'])
            ->push('slow down', 429, ['Retry-After' => '3600'])
            ->push('slow down', 429)]);
        $fetcher = $this->politeFetcher();
        try {
            $fetcher->get('https://www.example-news.com/story');
            $this->fail('a third 429 must fail');
        } catch (FetchException $e) {
            $this->assertSame('HTTP 429', $e->getMessage());
        }
        $this->assertSame([3.0, (float) SafeFetcher::RATE_LIMIT_MAX_WAIT], $this->waits);
        Http::assertSentCount(3);
    }

    public function test_no_wait_is_made_when_it_does_not_fit_in_the_time_left(): void
    {
        Http::fake(['*' => Http::sequence()->push('slow down', 429, ['Retry-After' => '5'])->push('<p>ok</p>', 200, ['Content-Type' => 'text/html'])]);
        $fetcher = $this->politeFetcher();
        $this->expectExceptionMessage('HTTP 429');
        try {
            $fetcher->get('https://www.example-news.com/story', timeout: 3.0);
        } finally {
            $this->assertSame([], $this->waits);
        }
    }

    public function test_other_errors_are_not_retried(): void
    {
        Http::fake(['*' => Http::sequence()->push('forbidden', 403)->push('<p>ok</p>', 200, ['Content-Type' => 'text/html'])]);
        $fetcher = $this->politeFetcher();
        $this->expectExceptionMessage('HTTP 403');
        try {
            $fetcher->get('https://www.example-news.com/story');
        } finally {
            $this->assertSame([], $this->waits);
            Http::assertSentCount(1);
        }
    }

    public function test_the_movement_stories_of_the_day_now_frame_their_claims_correctly(): void
    {
        Setting::put('newsroom.ai_movements_desk', true);
        // m7 (2026-12-13): refused twice although every sentence credits CONASADH.
        $claim = 'CONASADH said the fate of more than 400 missing Sahrawis must be disclosed.';
        $text = 'The Sahrawi National Human Rights Commission (CONASADH) said on 12 December that Sahrawi political prisoners face repression. '
            .'The commission also said the fate of more than 400 missing Sahrawis must be disclosed.';
        $this->assertSame([], MovementChecks::unattributedSentences($claim, 'CONASADH', $text));
        // The same sentence without the commission credited is still refused.
        $this->assertNotSame([], MovementChecks::unattributedSentences($claim, 'CONASADH', 'The fate of more than 400 missing Sahrawis must be disclosed.'));
    }
}
