<?php

namespace Tests\Feature\Newsroom;

use App\Services\Newsroom\TextChecks;
use PHPUnit\Framework\TestCase;

/**
 * G1 grounding text (TextChecks::visibleText and containsWords): the excerpt a reporter copies from the page as a browser
 * shows it must be found, and a changed excerpt must not. Pure functions: no database, no network. SIMULATION: the pages
 * are hand-written fixtures shaped like real news pages, not pages fetched from real sites.
 */
class GroundingTextTest extends TestCase
{
    private static function found(string $page, string $excerpt, ?string $charset = null): bool
    {
        return TextChecks::containsWords(TextChecks::visibleText($page, $charset), $excerpt);
    }

    /** R2-12: HTML lets a page leave out </head>; the body text must survive. */
    public function test_a_page_without_a_closing_head_tag_keeps_its_body_text(): void
    {
        $page = '<html><head><title>Flood report</title><meta charset="utf-8"><body><p>The governor said hello to the flood victims.</p></body></html>';
        $this->assertTrue(self::found($page, 'The governor said hello to the flood victims'));
        // The title is still not page text, with or without </head>.
        $this->assertFalse(self::found($page, 'Flood report'));
        $this->assertFalse(self::found('<html><head><title>Flood report</title></head><body><p>Other text.</p></body></html>', 'Flood report'));
    }

    /** R2-34, R2-46: inline tags and comments inside a word add no space in a browser. */
    public function test_markup_inside_a_word_does_not_split_it(): void
    {
        $this->assertTrue(self::found('<p><span class="dropcap">T</span>he Lagos State Government on Tuesday said 20 people died in the flood.</p>',
            'The Lagos State Government on Tuesday said 20 people died'));
        $this->assertTrue(self::found('<p>Nigeria finished 1<sup>st</sup> in the table.</p>', 'Nigeria finished 1st in the table'));
        $this->assertTrue(self::found('<p>The senate approved N<!-- -->500<!-- --> billion for roads</p>', 'The senate approved N500 billion for roads'));
        $this->assertTrue(self::found('<p>an extra<wbr>ordinary session</p>', 'an extraordinary session'));
        // Block-level tags, line breaks and images still separate words.
        $this->assertTrue(self::found('<p>first paragraph</p><p>second paragraph</p>', 'first paragraph second paragraph'));
        $this->assertFalse(self::found('<p>first</p><p>aid</p>', 'firstaid'));
        $this->assertFalse(self::found('line<br>break', 'linebreak'));
        $this->assertFalse(self::found('word<img src="x.png">play', 'wordplay'));
    }

    /** R2-47: one element of about 1 MB or more must not empty the whole page (PCRE backtrack limit). */
    public function test_a_large_inline_script_style_or_comment_does_not_empty_the_page(): void
    {
        $sentence = '<p>The governor said the budget rose sharply.</p>';
        foreach ([1_000_000, 1_500_000] as $size) {
            $pages = [
                'style in head' => '<html><head><style>'.str_repeat('a', $size).'</style></head><body>'.$sentence.'</body></html>',
                'json script' => '<html><body>'.$sentence.'<script id="__NEXT_DATA__" type="application/json">'.str_repeat('{"a":1}', intdiv($size, 7)).'</script></body></html>',
                'comment' => '<html><body>'.$sentence.'<!-- '.str_repeat('x', $size).' --></body></html>',
                'unclosed tag' => '<html><body>'.$sentence.'<div data-x="'.str_repeat('y', $size),
            ];
            foreach ($pages as $name => $page) {
                $this->assertTrue(self::found($page, 'The governor said the budget rose sharply'), $name.' '.$size);
            }
        }
        // The hidden text itself is still not visible, closed or not.
        $this->assertFalse(self::found('<p>a</p><script>var s = "secret words here";</script>', 'secret words here'));
        $this->assertFalse(self::found('<p>a</p><script>var s = "secret words here";', 'secret words here'));
        $this->assertFalse(self::found('<p>a</p><SCRIPT type="x">secret words here</SCRIPT >', 'secret words here'));
    }

    /** R2-67: one invalid byte on a UTF-8 page must not re-read every other character as Windows-1252. */
    public function test_one_stray_byte_does_not_re_decode_a_utf8_page(): void
    {
        $page = '<html><body><p>The minister said Nigeria’s budget of ₦5 trillion would pass.</p><aside>Related: The governor'."\xE2\x80".'</aside></body></html>';
        $this->assertTrue(self::found($page, 'Nigeria’s budget of ₦5 trillion would pass'));
        $this->assertTrue(self::found($page, 'The minister said Nigeria’s budget', 'utf-8'));
        // A real Windows-1252 page is still read as Windows-1252: by its bytes, its Content-Type or its meta charset.
        $legacy = '<p>Nigeria'."\x92".'s budget '."\x96".' a '."\x93".'big'."\x94".' plan</p>';
        $this->assertTrue(self::found($legacy, 'Nigeria’s budget – a “big” plan'));
        $this->assertTrue(self::found($legacy, 'Nigeria’s budget – a “big” plan', 'windows-1252'));
        $this->assertTrue(self::found('<meta charset="iso-8859-1"><p>Caf'."\xE9".' owner</p>', 'Café owner'));
    }

    /** R2-69: &#128;-&#159; are Windows-1252 characters in HTML5 (browsers show ’ – “ ”), not digits. */
    public function test_windows_1252_numeric_references_are_decoded_as_browsers_do(): void
    {
        $page = '<p>The ministry said Nigeria&#146;s 2024&#150;2026 plan was approved.</p>';
        $this->assertTrue(self::found($page, 'Nigeria’s 2024–2026 plan was approved'));
        $this->assertTrue(self::found($page, 'The ministry said Nigeria’s'));
        $this->assertTrue(self::found('<p>&#x93;Enough&#X94; he said&#x85;</p>', '“Enough” he said…'));
        $this->assertFalse(self::found($page, 'Nigeria 146 s 2024 150 2026'));
        // Other numeric references are decoded as before.
        $this->assertTrue(self::found('<p>24.2&#8239;percent &#x2014; up</p>', '24.2 percent — up'));
    }

    /** R2-10: grounding must not let an excerpt change the separator inside a number (G4 then reads the excerpt). */
    public function test_grounding_keeps_the_separator_inside_a_number(): void
    {
        $page = '<p>Inflation rose to 3.5% in November, while 1.5 million people lost jobs and 1,500 firms closed.</p>';
        $this->assertTrue(self::found($page, 'Inflation rose to 3.5% in November'));
        $this->assertTrue(self::found($page, 'while 1.5 million people lost jobs and 1,500 firms closed'));
        foreach (['Inflation rose to 3,5% in November', 'Inflation rose to 3 5% in November', 'while 1 5 million people lost jobs',
            'and 1 500 firms closed', 'and 1.500 firms closed', 'and 1500 firms closed'] as $changed) {
            $this->assertFalse(self::found($page, $changed), $changed);
        }
        // Punctuation that is not between two digits is still ignored.
        $this->assertTrue(self::found($page, 'in November while 1.5 million'));
        $this->assertTrue(self::found('<p>It rose 5. Then, it fell to 4,</p>', 'it rose 5 then it fell to 4'));
        $this->assertTrue(self::found('<p>N3.5bn (₦3.5 billion)</p>', 'N3.5bn ₦3.5 billion'));
    }
}
