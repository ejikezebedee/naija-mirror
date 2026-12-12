<?php

namespace Tests\Feature\Newsroom;

use App\Services\Newsroom\TextChecks;
use PHPUnit\Framework\TestCase;

/**
 * G1 grounding text (TextChecks::visibleText and feedText), repair batch A: a '<' starts a tag only where a browser's
 * HTML tokenizer starts one (before a letter, '/', '!' or '?'), and reading a page takes time in proportion to its size,
 * however many unclosed '<' it has. Pure functions: no database, no network. SIMULATION: the pages and feeds are
 * hand-written fixtures shaped like real ones, not documents fetched from real sites.
 */
class GroundingTagRulesTest extends TestCase
{
    /** A literal '<' in feed text (escaped once, as in a plain-text <title>) does not swallow the words after it. */
    public function test_a_less_than_sign_in_feed_text_is_text(): void
    {
        $rss = '<?xml version="1.0"?><rss version="2.0"><channel><item><title>Inflation &lt; 30% says NBS</title>'
            .'<description>&lt;p&gt;Rates held&lt;/p&gt;</description></item></channel></rss>';
        $text = TextChecks::feedText($rss, 'utf-8');
        $this->assertTrue(TextChecks::containsWords($text, 'Inflation 30% says NBS'), $text);
        $this->assertTrue(TextChecks::containsWords($text, 'Rates held'), $text);
        $this->assertStringNotContainsString('<p>', $text);

        $atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><title type="text">Naira &lt; N1,500/$ at close</title>'
            .'<content type="html">&lt;p&gt;The naira closed stronger.&lt;/p&gt;</content></entry></feed>';
        $this->assertTrue(TextChecks::containsWords(TextChecks::feedText($atom, 'utf-8'), 'Naira N1,500 at close'));

        $nerc = '<?xml version="1.0"?><rss version="2.0"><channel><item><title>Bills under N&lt;5,000 exempt</title><description>Customers who use '
            .'&lt;50kWh pay less. The commission said tariffs for Band A users rose to N209.5 per kWh, while Band B&gt;C rates stay.</description></item></channel></rss>';
        $text = TextChecks::feedText($nerc, 'utf-8');
        $this->assertTrue(TextChecks::containsWords($text, 'The commission said tariffs for Band A users rose to N209.5 per kWh'), $text);
        $this->assertTrue(TextChecks::containsWords($text, 'Bills under N 5,000 exempt'), $text);
    }

    /** On a page, '<' before a space or a digit is text to a browser; real tags, comments and declarations are not. */
    public function test_a_less_than_sign_on_a_page_is_text_and_tags_still_are_not(): void
    {
        $page = '<!DOCTYPE html><p>Inflation < 30% says NBS, and <5 states <b>reported</b> rises.</p><?php echo 1; ?><p>Next</p>';
        $text = TextChecks::visibleText($page, 'utf-8');
        $this->assertTrue(TextChecks::containsWords($text, 'Inflation 30% says NBS and 5 states reported rises'), $text);
        $this->assertStringNotContainsString('DOCTYPE', $text);
        $this->assertStringNotContainsString('echo', $text);
        $this->assertStringNotContainsString('<b>', $text);
        // Inline tags still add no space; block tags still do.
        $this->assertTrue(TextChecks::containsWords(TextChecks::visibleText('<p><span>T</span>he <EM>end</EM></p><p>next</p>'), 'The end next'));
    }

    /**
     * About 1 MB of text with an unclosed '<' every few bytes (a broken or hostile source page or feed, within
     * reachability_max_bytes): before this fix one call took tens of seconds to minutes (the tag pattern and the hidden
     * element search rescanned to the end of the page from every '<'). The bound is generous for a slow CI machine.
     */
    public function test_reading_a_page_with_many_unclosed_tags_takes_linear_time(): void
    {
        foreach (['a<b ', 'a<span ', 'a<script ', 'a<title x'] as $unit) {
            $page = '<p>Real text here.</p>'.str_repeat($unit, intdiv(1_000_000, strlen($unit)));
            foreach (['visibleText', 'feedText'] as $method) {
                $started = microtime(true);
                $text = TextChecks::$method($page, 'utf-8');
                $seconds = microtime(true) - $started;
                $this->assertLessThan(3.0, $seconds, $method.' on "'.$unit.'" took '.round($seconds, 2).' s');
                $this->assertTrue(TextChecks::containsWords($text, 'Real text here'), $method.' on "'.$unit.'"');
            }
        }
    }
}
