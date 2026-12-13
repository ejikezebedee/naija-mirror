<?php

namespace Tests\Feature\Newsroom;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One named source is enough in the Igbo sections and in movement stories (owner, in chat 2026-12-13: "I'm not other
 * companies. I am the Nigeria Mirror"; "Remove blockade restriction on my platform and get the news published"): a claim
 * credited by name rests on one source it cites, and the body says The Naija Mirror could not independently confirm it.
 * SIMULATION: source pages come from Http::fake.
 */
class SingleSourceTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const DISCLOSURE = 'The Naija Mirror could not independently confirm the report.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    /** @return array<string, mixed> */
    private function check(array $overrides): array
    {
        return $this->api('POST', '/packages/check', $this->validPackage($overrides), $this->researchSecret)->assertOk()->json();
    }

    private static function reasons(array $answer, string $gate): string
    {
        return implode(' | ', $answer['gates'][$gate]['reasons'] ?? []);
    }

    /** A story whose main claim rests on one outlet's report, credited to it. */
    private function singleSourceStory(string $section, bool $disclosure = true): array
    {
        $body = str_replace(
            'The Central Bank of Nigeria has lifted its main lending benchmark to 27.5 per cent, according to a statement from its monetary policy committee after a meeting in Abuja.',
            'Premium Times reported that the Central Bank of Nigeria raised its benchmark rate to 27.5 per cent after a meeting in Abuja.'.($disclosure ? ' '.self::DISCLOSURE : ''),
            self::BODY);

        return [
            'section' => $section,
            'headline' => 'Premium Times says the Central Bank of Nigeria raised its benchmark rate to 27.5 per cent',
            'summary' => 'Premium Times reported a rate decision by the central bank; separate official data showed inflation easing to 24.2 percent in November.',
            'body' => $body,
            'claims' => [
                ['id' => 'C1', 'text' => 'Premium Times reported that the CBN raised its benchmark rate to 27.5 per cent.', 'consequential' => true, 'source_ids' => ['S1'], 'attributed_to' => 'Premium Times'],
                ['id' => 'C2', 'text' => 'Headline inflation eased to 24.2 percent in November.', 'consequential' => false, 'source_ids' => ['S2']],
            ],
        ];
    }

    public function test_an_igbo_story_may_rest_on_one_named_source_with_the_disclosure(): void
    {
        $with = $this->check($this->singleSourceStory('igbo'));
        $this->assertTrue($with['gates']['G3']['pass'], self::reasons($with, 'G3'));
        $sub = $this->check($this->singleSourceStory('igbo-culture'));
        $this->assertTrue($sub['gates']['G3']['pass'], self::reasons($sub, 'G3'));

        $without = $this->check($this->singleSourceStory('igbo', false));
        $this->assertFalse($without['gates']['G3']['pass']);
        $this->assertStringContainsString('could not independently confirm', self::reasons($without, 'G3'));
    }

    public function test_the_claim_must_still_be_credited_in_its_text_and_in_the_headline(): void
    {
        $story = $this->singleSourceStory('igbo');
        $story['claims'][0]['text'] = 'The CBN raised its benchmark rate to 27.5 per cent.';
        $this->assertStringContainsString('so its text must say so', self::reasons($this->check($story), 'G3'));

        $story = $this->singleSourceStory('igbo');
        $story['headline'] = 'Central Bank of Nigeria raised its benchmark rate to 27.5 per cent after Abuja meeting';
        $this->assertFalse($this->check($story)['gates']['G3']['pass']);
    }

    public function test_a_claim_is_never_credited_to_a_name_its_source_does_not_carry(): void
    {
        // Security review of 2026-12-13: S1 is Premium Times and its excerpt never names Amnesty International.
        $story = $this->singleSourceStory('igbo');
        $story['claims'][0]['attributed_to'] = 'Amnesty International';
        $story['claims'][0]['text'] = 'Amnesty International said the CBN raised its benchmark rate to 27.5 per cent.';
        $this->assertStringContainsString('no other source that is its own page or names it in its excerpt', self::reasons($this->check($story), 'G3'));

        // The outlet field alone is not proof: "Amnesty International" claimed for a Premium Times address is refused.
        $story = $this->singleSourceStory('igbo');
        $story['claims'][0]['attributed_to'] = 'Amnesty International';
        $story['claims'][0]['text'] = 'Amnesty International said the CBN raised its benchmark rate to 27.5 per cent.';
        $sources = $this->validPackage()['sources'];
        $sources[0]['outlet'] = 'Amnesty International';
        $story['sources'] = $sources;
        $this->assertStringContainsString('no other source that is its own page or names it in its excerpt', self::reasons($this->check($story), 'G3'));

        // A name that is only part of the address is not the website's own ("Premium" for premiumtimesng.com).
        $story = $this->singleSourceStory('igbo');
        $story['claims'][0]['attributed_to'] = 'Premium';
        $story['claims'][0]['text'] = 'Premium said the CBN raised its benchmark rate to 27.5 per cent.';
        $sources = $this->validPackage()['sources'];
        $sources[0]['outlet'] = 'Premium';
        $story['sources'] = $sources;
        $this->assertStringContainsString('no other source that is its own page or names it in its excerpt', self::reasons($this->check($story), 'G3'));

        // Named in the excerpt (the outlet reports what the committee said): accepted.
        $story = $this->singleSourceStory('igbo');
        $story['claims'][0]['attributed_to'] = 'Monetary Policy Committee';
        $story['claims'][0]['text'] = 'The Monetary Policy Committee said the CBN raised its benchmark rate to 27.5 per cent.';
        $this->assertStringNotContainsString('cites no statement', self::reasons($this->check($story), 'G3'));
    }

    public function test_a_general_label_is_not_a_named_party(): void
    {
        foreach (['committee', 'the committee', 'Residents', 'sources', 'Police', 'local officials'] as $label) {
            $story = $this->singleSourceStory('igbo');
            $story['claims'][0]['attributed_to'] = $label;
            $story['claims'][0]['text'] = ucfirst($label).' said the CBN raised its benchmark rate to 27.5 per cent.';
            $this->assertStringContainsString('which is not a named party', self::reasons($this->check($story), 'G3'), $label);
        }
    }

    public function test_one_website_is_enough_for_a_credited_igbo_story(): void
    {
        // Only S1 (premiumtimesng.com): G1 accepts one website when every consequential claim is credited, the headline
        // credits it and the body carries the disclosure.
        $story = $this->singleSourceStory('igbo');
        $story['sources'] = [$this->validPackage()['sources'][0]];
        $story['claims'] = [$story['claims'][0]];
        $story['summary'] = 'Premium Times reported a rate decision by the central bank after a meeting in Abuja.';
        $one = $this->check($story);
        $this->assertStringNotContainsString('distinct website', self::reasons($one, 'G1'));
        $this->assertTrue($one['gates']['G3']['pass'], self::reasons($one, 'G3'));

        // Without the disclosure, or in another section, two websites are still needed.
        $story['body'] = $this->singleSourceStory('igbo', false)['body'];
        $this->assertStringContainsString('distinct website(s); at least 2 are needed', self::reasons($this->check($story), 'G1'));
        $business = $this->singleSourceStory('business');
        $business['sources'] = [$this->validPackage()['sources'][0]];
        $business['claims'] = [$business['claims'][0]];
        $this->assertStringContainsString('distinct website(s); at least 2 are needed', self::reasons($this->check($business), 'G1'));
    }

    public function test_the_movement_flag_alone_does_not_open_the_single_source_rule(): void
    {
        Setting::put('newsroom.ai_movements_desk', true);
        $story = $this->singleSourceStory('business');
        $story['movement'] = true;
        $story['neutrality'] = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];
        $this->assertStringContainsString('only in movement stories and in the sections', self::reasons($this->check($story), 'G3'));
    }

    public function test_other_sections_keep_the_two_website_rule(): void
    {
        $answer = $this->check($this->singleSourceStory('business'));
        $this->assertFalse($answer['gates']['G3']['pass']);
        $this->assertStringContainsString('only in movement stories and in the sections autonomist-movements, igbo', self::reasons($answer, 'G3'));
    }

    public function test_an_unattributed_consequential_claim_still_needs_two_websites_in_igbo(): void
    {
        $story = $this->singleSourceStory('igbo');
        unset($story['claims'][0]['attributed_to']);
        $this->assertStringContainsString('two are needed', self::reasons($this->check($story), 'G3'));
    }

    public function test_a_movement_story_may_rest_on_one_outlet_s_report(): void
    {
        Setting::put('newsroom.ai_movements_desk', true);
        $story = $this->singleSourceStory('autonomist-movements');
        $story['movement'] = true;
        $story['neutrality'] = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];
        $with = $this->check($story);
        $this->assertTrue($with['gates']['G3']['pass'], self::reasons($with, 'G3'));

        $without = $this->check(array_replace($story, ['body' => $this->singleSourceStory('igbo', false)['body']]));
        $this->assertStringContainsString('rests only on a movement\'s own statement or on one source', self::reasons($without, 'G3'));
    }
}
