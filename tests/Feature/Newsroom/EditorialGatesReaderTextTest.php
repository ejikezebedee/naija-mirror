<?php

namespace Tests\Feature\Newsroom;

use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\TextChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * G2, G4 and G5 read what readers see and refuse what they should, without refusing honest copy (review round 2,
 * findings R2-4 ... R2-77). Pure text checks plus the gates on in-memory packages; nothing is fetched (G1 is not run),
 * so no network is involved.
 */
class EditorialGatesReaderTextTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private EditorialGates $gates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->gates = app(EditorialGates::class);
    }

    /** @param array<string, mixed> $p */
    private function g4(array $p): string
    {
        return implode(' | ', $this->gates->g4Traceability($p)->reasons);
    }

    /** @param array<string, mixed> $p */
    private function g5(array $p): string
    {
        return implode(' | ', $this->gates->g5Rights($p)->reasons);
    }

    /** A valid package whose first source has this excerpt and whose body ends with these paragraphs. */
    private function withExcerpt(string $excerpt, string $extra, array $overrides = []): array
    {
        $p = $this->validPackage(['body' => self::BODY."\n\n".$extra] + $overrides);
        $p['sources'][0]['excerpt'] = $excerpt;

        return $p;
    }

    public function test_r2_4_a_quotation_across_a_soft_line_break_is_a_quotation(): void
    {
        $excerpt = 'the government has decided after long deliberation to suspend all fuel imports from neighbouring countries with immediate effect';
        $body = "The minister said \"the government has decided after long deliberation to suspend all fuel imports\nfrom neighbouring countries with immediate effect\" on Monday.";
        $this->assertCount(1, TextChecks::quotations($body));
        $this->assertStringContainsString('quotes must be under 15 words', $this->g5($this->withExcerpt($excerpt, $body)));
    }

    public function test_r2_6_every_double_quote_style_and_entity_quotes_are_quotations(): void
    {
        foreach (['&ldquo;%s&rdquo;', '&quot;%s&quot;', '&#8220;%s&#8221;', '”%s”', '“%s"', '"%s”', '‹%s›', '「%s」', '»%s«'] as $style) {
            $body = 'Residents said '.sprintf($style, 'we were abandoned by the government').' on Monday.';
            $this->assertStringContainsString('not a declared quote', $this->g5($this->validPackage(['body' => self::BODY."\n\n".$body])), $style);
        }
    }

    public function test_r2_7_only_the_closing_sources_list_and_the_exact_disclosure_are_left_out_of_g4(): void
    {
        foreach (['Source: police said 500 people were killed in the attack.' => '500',
            'This report was prepared with AI assistance after 300 soldiers were killed.' => '300',
            'Sources: police said 500 people were killed in the attack.' => '500'] as $line => $figure) {
            $this->assertStringContainsString('"'.$figure.'"', $this->g4($this->validPackage(['body' => self::BODY."\n\n".$line])), $line);
        }
        // The closing lines themselves (links only, and the fixed disclosure) are still left out.
        $closing = self::BODY."\n\nSources: [France 24](https://www.premiumtimesng.com/business/2025/12/10/cbn-778.html), [NBS](https://nbs.gov.ng/news/inflation-november)"
            ."\nThis report was prepared with AI assistance and checked against the sources listed.";
        $this->assertSame('', $this->g4($this->validPackage(['body' => $closing])));
    }

    public function test_r2_8_entities_and_intraword_emphasis_do_not_hide_figures_or_copying(): void
    {
        $copied = 'The Central Bank of Nige&shy;ria raised its bench&shy;mark interest rate to 27.5 per cent on Tuesday.';
        $this->assertStringContainsString('consecutive words copied', $this->g5($this->validPackage(['body' => self::BODY."\n\n".$copied])));

        $p = $this->withExcerpt('Rate raised to 27.5 per cent; 2 people and 5 states affected.', 'Officials said 2&shy;5 people were hurt.');
        $this->assertStringContainsString('"25"', $this->g4($p));
        $this->assertStringContainsString('"five hundred"', $this->g4($this->validPackage(['body' => self::BODY."\n\nOfficials said fi*ve* hundred people were hurt."])));
    }

    public function test_r2_9_a_declared_quote_must_be_whole_words_of_its_excerpt(): void
    {
        $p = $this->withExcerpt('The minister said he was unwilling to resign over the scandal at the bank.', 'The minister said he was "willing to resign".',
            ['quotes' => [['text' => 'willing to resign', 'source_id' => 'S1', 'speaker' => 'the minister']]]);
        $this->assertStringContainsString('quote 1 is not in the excerpt of source S1', $this->g5($p));
    }

    public function test_r2_13_a_decade_apostrophe_and_a_plural_possessive_are_not_a_quotation(): void
    {
        $this->assertSame([], TextChecks::quotations("Since the '80s, many Nigerian traders' shops have closed."));
        $this->assertSame([], TextChecks::quotations('Since the ‘80s, many Nigerian traders’ shops have closed.'));
        $this->assertSame('', $this->g5($this->validPackage(['body' => self::BODY."\n\nSince the '80s, Nigerian traders' shops have closed."])));
    }

    public function test_r2_14_and_r2_66_attributed_quotes_with_other_verbs_or_abbreviated_titles_are_exempt_from_the_copy_check(): void
    {
        $quote = 'We will not allow anyone to sabotage the reforms of this administration';
        foreach (['“'.$quote.',” the minister stressed.', '“'.$quote.',” Gov. Abba Yusuf said.', 'According to Prof. Oloyede, “'.$quote.'.”',
            '“'.$quote.',” the minister wrote on Monday.'] as $sentence) {
            $p = $this->withExcerpt($quote.', the minister said in Abuja.', $sentence,
                ['quotes' => [['text' => $quote, 'source_id' => 'S1', 'speaker' => 'the minister']]]);
            $this->assertSame('', $this->g5($p), $sentence);
        }
        // Without attribution the run is still copying.
        $p = $this->withExcerpt($quote.', the minister said in Abuja.', '“'.$quote.'.”');
        $this->assertStringContainsString('consecutive words copied', $this->g5($p));
    }

    public function test_r2_33_the_verb_may_and_the_noun_march_are_not_months(): void
    {
        $this->assertNull(TextChecks::unsupportedFigure('Rescuers said about 20 people were feared dead after the building collapsed.',
            'Officials said up to 20 may have died when the three-storey building collapsed in Kano'));
        $this->assertNull(TextChecks::unsupportedFigure('15 protesters were arrested.', '15 march participants were arrested'));
        // Real dates still are dates: a source date allows only a date.
        $this->assertSame('20', TextChecks::unsupportedFigure('Rescuers said 20 people died.', 'The rally was held on 20 May in Abuja.'));
        $this->assertSame('20', TextChecks::unsupportedFigure('Rescuers said 20 people died.', 'The rally was held on the 20th of march.'));
        $this->assertNull(TextChecks::unsupportedFigure('The rally was held on 20 May.', 'The rally was held on May 20.'));
    }

    public function test_r2_35_g2_accepts_only_iso_dates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11T12:00:00Z'));
        try {
            foreach (['12/11/2026', '11/12/2026', 'Yesterday', '2 hours ago', 'now', 'December 10', '2026-02-30', '2026-12-10T25:00:00Z', '2026-12-10T10:00:00'] as $bad) {
                $this->assertStringContainsString('event_date is missing or not a date', implode(' | ', $this->gates->g2Dates($this->validPackage(['event_date' => $bad]))->reasons), $bad);
                $p = $this->validPackage();
                $p['sources'][0]['published_at'] = $bad;
                $this->assertStringContainsString('source S1: published_at is not a date', implode(' | ', $this->gates->g2Dates($p)->reasons), $bad);
            }
            // A date alone is midnight UTC; a date and time needs Z or an offset.
            foreach (['2026-12-10', '2026-12-10T18:30:00+01:00', '2026-12-10T18:30Z', '2026-12-10 18:30:00.250+0100'] as $good) {
                $p = $this->validPackage(['event_date' => $good]);
                $p['sources'][0]['published_at'] = $good;
                $this->assertTrue($this->gates->g2Dates($p)->pass, $good.': '.implode(' | ', $this->gates->g2Dates($p)->reasons));
            }
            // 2026-12-08 is midnight UTC on 8 December: 84 hours ago, too old for news.
            $this->assertStringContainsString('too old for a news story', implode(' | ', $this->gates->g2Dates($this->validPackage(['event_date' => '2026-12-08']))->reasons));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_r2_36_attributed_quotes_in_any_quote_style_are_exempt_from_the_copy_check(): void
    {
        $excerpt = 'Speaking in Calabar, Umo Eno said: "We will complete the coastal highway section before the end of 2027."';
        $quote = 'We will complete the coastal highway section before the end of 2027.';
        foreach (['‘%s’', "'%s'", '«%s»', '„%s“', '"%s"', '“%s”'] as $style) {
            $this->assertSame('', $this->g5($this->withExcerpt($excerpt, 'Governor Umo Eno said: '.sprintf($style, $quote))), $style);
        }
    }

    public function test_r2_38_a_figure_is_never_read_across_two_excerpts(): void
    {
        $excerpts = ['The number of new polling units approved by INEC rose to 5', 'billion naira was released to the commission on Monday, the minister said'];
        $this->assertSame('₦5 billion', TextChecks::unsupportedFigure('The commission received ₦5 billion this week.', $excerpts));
        $this->assertSame('five billion', TextChecks::unsupportedFigure('The commission received five billion naira.', ['It rose to five', 'billion naira was released']));
    }

    public function test_r2_39_unicode_hyphens_join_figures_like_ascii_hyphens(): void
    {
        foreach (["\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}"] as $dash) {
            $this->assertNull(TextChecks::unsupportedFigure('The state borrowed ₦5'.$dash.'billion.', 'It cost ₦5 billion'), bin2hex($dash));
            $this->assertNotNull(TextChecks::unsupportedFigure('The state borrowed ₦5'.$dash.'billion.', 'It cost ₦5'), bin2hex($dash));
            $this->assertNull(TextChecks::unsupportedFigure('twenty'.$dash.'five people', '25 people'), bin2hex($dash));
        }
    }

    public function test_r2_41_contractions_count_as_one_word_in_the_quote_limit(): void
    {
        $quote = "We don't think it's fair that the government won't pay what it owes";
        $p = $this->withExcerpt($quote.', the union said on Monday.', 'The union said: "'.$quote.'."',
            ['quotes' => [['text' => $quote, 'source_id' => 'S1', 'speaker' => 'the union']]]);
        $this->assertSame('', $this->g5($p));
        $this->assertSame(13, TextChecks::quoteWordCount($quote));
    }

    public function test_r2_43_a_fullwidth_quote_mark_cannot_split_a_copied_quotation(): void
    {
        $excerpt = 'the federal government will remove the remaining fuel subsidy in the first quarter of next year and use the savings for roads';
        $body = "The minister said \"the \u{FF02} federal government will remove the remaining fuel subsidy in the first quarter of next year and use the savings for roads\" on Monday.";
        $reasons = $this->g5($this->withExcerpt($excerpt, $body));
        $this->assertTrue(str_contains($reasons, 'consecutive words copied') || str_contains($reasons, 'quotes must be under 15 words'), $reasons);
    }

    public function test_r2_61_text_that_only_looks_like_a_link_definition_or_destination_is_checked(): void
    {
        $this->assertStringContainsString('"45"', $this->g4($this->validPackage(['body' => self::BODY."\n\n[Update]: Police said 45 people were killed in Kaduna."])));
        $this->assertStringContainsString('45%', $this->g4($this->validPackage(['body' => self::BODY."\n\nMore text \\[rose to\\](45%) here."])));
        $this->assertStringContainsString('"45"', $this->g4($this->validPackage(['body' => self::BODY."\n\nPolice said `45` people were killed."])));
        // A real link keeps its text and drops its address; a real reference definition is not shown.
        $this->assertSame('', $this->g4($this->validPackage(['body' => self::BODY."\n\nSee [the report][r].\n\n[r]: https://nbs.gov.ng/news/inflation-2025-99"])));
    }

    public function test_r2_62_scale_abbreviations_keep_their_scale(): void
    {
        $this->assertSame('$3trn', TextChecks::unsupportedFigure('Exports reached $3trn last year.', 'exports reached $3 bln, the ministry said'));
        $this->assertNull(TextChecks::unsupportedFigure('The FG plans to borrow N5 trillion next year.', 'the federal government plans to borrow N5trn in 2027'));
        $this->assertNull(TextChecks::unsupportedFigure('It raised $3 billion.', 'it raised $3 bln'));
        $this->assertNull(TextChecks::unsupportedFigure('It raised N4.5 million.', 'it raised N4.5mln'));
        $this->assertSame('$3b', TextChecks::unsupportedFigure('It raised $3b.', 'it raised $3 million'));
    }

    public function test_r2_64_a_markdown_block_quote_is_a_quotation(): void
    {
        $invented = self::BODY."\n\n> We will arrest the governor before Christmas.\n\n— Police spokesperson Muyiwa Adejobi";
        $this->assertStringContainsString('the body quotes words that are not a declared quote', $this->g5($this->validPackage(['body' => $invented])));
        // A block quote of excerpt words, with its attribution line, is allowed.
        $fromExcerpt = self::BODY."\n\n> raised its benchmark interest rate\n>\n> — the monetary policy committee";
        $this->assertSame('', $this->g5($this->validPackage(['body' => $fromExcerpt])));
    }

    public function test_r2_65_the_pronoun_one_and_ordinals_are_not_figures(): void
    {
        $this->assertNull(TextChecks::unsupportedFigure('Police said no one was hurt.', 'police said nobody was hurt'));
        $this->assertNull(TextChecks::unsupportedFigure('It is one of the largest markets in Lagos.', 'the market is large'));
        $this->assertNull(TextChecks::unsupportedFigure('They blamed one another for the one-off payment.', 'the payment'));
        $this->assertNull(TextChecks::unsupportedFigure('Nigeria in the twenty-first century.', 'Nigeria'));
        // A count of one is still a figure.
        $this->assertSame('one', TextChecks::unsupportedFigure('Police said one person was killed.', 'police said two people were killed'));
    }

    public function test_r2_77_the_sources_line_addresses_are_not_copied_text(): void
    {
        $url = 'https://punchng.com/tinubu-swears-in-new-ministers-urges-them-to-deliver-on-renewed-hope-agenda/';
        $p = $this->withExcerpt('Tinubu swears in new ministers, urges them to deliver on Renewed Hope agenda for all',
            'Sources: [Punch]('.$url.'), [NBS](https://nbs.gov.ng/news/inflation-november)');
        $p['sources'][0]['url'] = $url;
        $this->assertSame('', $this->g5($p));
        // Also a link in the text, and a bare address.
        $p['body'] = self::BODY."\n\nThe [Punch report]($url) and $url describe the ceremony.";
        $this->assertSame('', $this->g5($p));
    }
}
