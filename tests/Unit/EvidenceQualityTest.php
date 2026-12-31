<?php

namespace Tests\Unit;

use App\Services\Newsroom\EvidenceQuality;
use Tests\TestCase;

final class EvidenceQualityTest extends TestCase
{
    /** @return array<string, mixed> */
    private function report(): array
    {
        return [
            'headline' => 'Floods damage twelve houses in Enugu',
            'summary' => 'Council engineers have inspected the damaged houses following the storm near the market.',
            'body' => 'Council engineers say twelve houses in Enugu suffered damage in flooding near a market on Tuesday. The district chair asked residents to stay away from damaged walls while safety teams assess the area. Inspectors say a blocked drain diverted water into a residential street. Rescue workers provided families with tents at a nearby school.',
            'claims' => [['id' => 'C1', 'text' => 'Floods damaged twelve houses in Enugu.', 'consequential' => true, 'source_ids' => ['a', 'b']]],
            'sources' => [
                ['id' => 'a', 'url' => 'https://one.com.ng/alert', 'outlet' => 'Local News', 'excerpt' => 'Inspectors in Enugu recorded damage to 12 houses near the main market.'],
                ['id' => 'b', 'url' => 'https://two.com.ng/news', 'outlet' => 'Evening Star', 'excerpt' => 'Twelve houses were damaged after water poured through a street in Enugu, the council says.'],
            ],
        ];
    }

    /** @return array{id: int,title: string,excerpt: string,body: string} */
    private function earlier(): array
    {
        $p = $this->report();

        return ['id' => 46, 'title' => 'Council examines flooded houses in Enugu', 'excerpt' => $p['summary'], 'body' => $p['body']];
    }

    public function test_two_distinct_outlets_supporting_the_same_fact_do_not_trigger_warnings(): void
    {
        $this->assertSame([], EvidenceQuality::findings($this->report(), []));
    }

    public function test_copied_reports_and_outlet_aliases_do_not_count_as_two_independent_accounts(): void
    {
        $p = $this->report();
        $p['sources'][1]['excerpt'] = $p['sources'][0]['excerpt'].' City officials confirmed.';
        $this->assertSame(['source_independence'], array_column(EvidenceQuality::findings($p, []), 'code'));
        $p = $this->report();
        $p['sources'][1]['url'] = 'https://local.one.com.ng/news';
        $this->assertSame(['source_independence'], array_column(EvidenceQuality::findings($p, []), 'code'));
        $p = $this->report();
        $p['sources'][1]['outlet'] = 'LOCAL NEWS';
        $this->assertSame(['source_independence'], array_column(EvidenceQuality::findings($p, []), 'code'));
    }

    public function test_an_unrelated_figure_or_an_uncited_source_does_not_confirm_a_claim(): void
    {
        $p = $this->report();
        $p['sources'][] = ['id' => 'c', 'url' => 'https://three.com.ng/news', 'excerpt' => 'Twelve houses in Enugu are damaged.'];
        $p['sources'][1]['excerpt'] = 'The football captain scored 12 goals this season.';
        $issues = EvidenceQuality::findings($p, []);
        $this->assertSame(['source_support'], array_column($issues, 'code'));
        $this->assertFalse($issues[0]['hold']);
    }

    public function test_matching_sentences_on_grounded_pages_can_supply_missing_context_without_joining_unrelated_figures(): void
    {
        $p = $this->report();
        $p['sources'][1]['excerpt'] = 'The council also surveyed the surrounding area.';
        $this->assertSame(['source_support'], array_column(EvidenceQuality::findings($p, []), 'code'));
        $pages = ['b' => 'Floods damaged twelve houses in Enugu, engineers said on Tuesday.'];
        $this->assertSame([], EvidenceQuality::findings($p, [], $pages));
        $this->assertSame(['source_support'], array_column(EvidenceQuality::findings($p, [], [
            'b' => 'Floods damaged houses in Enugu on Tuesday. Twelve football clubs announced new transfers.',
        ]), 'code'));
        $this->assertSame(['source_support'], array_column(EvidenceQuality::findings($p, [], ['a' => $pages['b']] + $pages), 'code'));
    }

    public function test_disagreement_on_a_specific_measure_is_flagged_without_revealing_excerpts_or_stopping_the_desk(): void
    {
        $p = $this->report();
        $p['sources'][1]['excerpt'] = 'Council spokesman says the latest Enugu toll is 14 houses and 12 students were evacuated.';
        $issues = EvidenceQuality::findings($p, []);
        $this->assertContains('source_conflict', array_column($issues, 'code'));
        $this->assertNotContains(true, array_column($issues, 'hold'));
        $this->assertStringNotContainsString('spokesman', json_encode($issues, JSON_THROW_ON_ERROR));
        $p['sources'][1]['excerpt'] = 'The council in Enugu found 12 houses damaged and 14 students needed help.';
        $this->assertSame([], EvidenceQuality::findings($p, []));
    }

    public function test_a_movement_statement_is_not_independent_confirmation_but_attributed_claims_keep_their_own_rules(): void
    {
        $p = $this->report();
        $p['sources'][1]['type'] = 'movement_statement';
        $this->assertSame(['source_independence'], array_column(EvidenceQuality::findings($p, []), 'code'));
        $p['claims'][0]['attributed_to'] = 'Residents Association';
        $this->assertSame([], EvidenceQuality::findings($p, []));
    }

    public function test_an_identical_article_with_new_headline_and_source_links_is_held_but_not_its_own_correction(): void
    {
        $p = $this->report();
        $p['body'] .= "\n\nSources: [Local News](https://one.com.ng/alert)";
        $issues = EvidenceQuality::findings($p, [$this->earlier()]);
        $this->assertSame(['story_duplicate'], array_column($issues, 'code'));
        $this->assertTrue($issues[0]['hold']);
        $this->assertStringContainsString('#46', $issues[0]['message']);
        $p['change'] = ['story' => 46, 'type' => 'correction'];
        $this->assertSame([], EvidenceQuality::findings($p, [$this->earlier()]));
    }

    public function test_a_followup_with_new_information_only_prompts_review_and_an_unrelated_story_has_no_warning(): void
    {
        $p = $this->report();
        $p['body'] .= ' By Wednesday evening, every displaced family had been offered temporary housing.';
        $issues = EvidenceQuality::findings($p, [$this->earlier()]);
        $this->assertSame(['story_overlap'], array_column($issues, 'code'));
        $this->assertFalse($issues[0]['hold']);
        $other = ['id' => 49, 'title' => 'Enugu coaches celebrate a title', 'excerpt' => 'League champions arrive in Enugu.', 'body' => 'Visiting fans celebrated the victory with the players in the stands.'];
        $this->assertSame([], EvidenceQuality::findings($p, [$other]));
    }
}
