<?php

namespace Tests\Unit;

use App\Services\Newsroom\CopyQuality;
use PHPUnit\Framework\TestCase;

final class CopyQualityTest extends TestCase
{
    public function test_goal_total_and_distinct_scoring_matches_are_checked_together(): void
    {
        $p = [
            'headline' => 'Aliyu Baba moves to joint second in the NPFL scoring chart',
            'summary' => 'Sporting Lagos forward Aliyu Baba has eight goals and four assists.',
            'body' => 'Sporting Lagos forward Aliyu Baba is joint second in the NPFL scoring chart. '
                .'Seven of his eight goals have come away from home, in 19 league appearances, and the 21-year-old '
                .'has scored in seven of Sporting Lagos’ 10 away games. The list includes Ranchers Bees, who conceded to him twice.',
        ];
        $issues = CopyQuality::findings($p);
        $this->assertSame(['math'], array_column($issues, 'code'));
        $this->assertStringContainsString('at least 8', $issues[0]['message']);
        $this->assertFalse($issues[0]['hold']);
        $p['body'] = str_replace('in seven of', 'in six of', $p['body']);
        $this->assertSame([], CopyQuality::findings($p));
    }

    public function test_appearances_are_not_the_same_as_scoring_in_each_game(): void
    {
        $this->assertSame([], CopyQuality::findings(['body' => 'The striker scored seven away goals in seven away games, including a brace in the opener.']));
    }

    public function test_impossible_subsets_and_percentages_are_held(): void
    {
        foreach (['Nine of the eight seats changed hands.', 'She won **12** out of 10 games.', 'They had 7 out of 10 (60%).'] as $copy) {
            $issues = CopyQuality::findings(['body' => $copy]);
            $this->assertSame(['math'], array_column($issues, 'code'), $copy);
            $this->assertTrue($issues[0]['hold']);
        }
    }

    public function test_valid_fractions_and_rounding_pass(): void
    {
        foreach (['The party took 12 of the 16 seats.', 'That is 2 out of 3 (67%).', 'Twelve of twenty-five students attended.',
            'Twenty two out of 100 (22%).', 'The average was 1.5 of 3 games.', 'He scored eight of his eleven goals in the league.'] as $copy) {
            $this->assertSame([], CopyQuality::findings(['body' => $copy]), $copy);
        }
    }

    public function test_summary_must_cover_the_event_not_just_the_team(): void
    {
        $p = [
            'title' => 'Rangers International players and officials hurt in road crash, club says',
            'excerpt' => 'Rangers lost 2-0 at Plateau United in Jos, and the Enugu side stay third in the NPFL table with 35 points.',
            'body' => 'Rangers International players were hurt in a road crash in Isuochi while returning to Enugu. Rangers lost 2-0 in Jos.',
        ];
        $issues = CopyQuality::findings($p);
        $this->assertSame(['alignment'], array_column($issues, 'code'));
        $this->assertFalse($issues[0]['hold']);
        $p['excerpt'] = 'Some members of the travelling party were injured in a collision near Isuochi.';
        $this->assertSame([], CopyQuality::findings($p));
    }

    public function test_unrelated_lead_triggers_an_advisory(): void
    {
        $p = ['headline' => 'University announces new teaching appointments', 'summary' => 'The university has promoted staff.',
            'body' => 'The Lagos port reopened for cargo after extensive delays due to heavy rain.'];
        $this->assertSame(['alignment'], array_column(CopyQuality::findings($p), 'code'));
    }

    public function test_order_must_be_named_in_the_copy_not_just_in_sources(): void
    {
        $p = ['body' => "Kanu said those behind the directive ignored his instructions. He denied authorising the order.\n\nSources: [Monday sit-at-home order](https://example.org/news)"];
        $issues = CopyQuality::findings($p);
        $this->assertSame(['context'], array_column($issues, 'code'));
        $this->assertFalse($issues[0]['hold']);
        $original = 'According to him, those behind the directive ignored his instructions, and his younger brother, Kanunta Kanu, publicly disowned the order on his behalf. He insisted that he never authorised the order.';
        $this->assertSame(['context'], array_column(CopyQuality::findings(['body' => $original]), 'code'));
        $p['body'] = 'Kanu denied authorising the Monday sit-at-home order. He said those behind the directive ignored him.';
        $this->assertSame([], CopyQuality::findings($p));
    }

    public function test_explanations_and_topic_synonyms_are_respected(): void
    {
        foreach (['The directive requires schools to close. The order was challenged.',
            'The order to halt evictions remains in force.', 'The education bill passed. The legislation protects children.',
            'The agreement between the parties ended the dispute.', 'The treaty was signed. The pact on arms expires tomorrow.'] as $copy) {
            $this->assertSame([], CopyQuality::findings(['body' => $copy]), $copy);
        }
        $this->assertSame(['context'], array_column(CopyQuality::findings(['body' => 'Lawmakers rejected the bill.']), 'code'));
    }
}
