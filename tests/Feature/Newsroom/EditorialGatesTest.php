<?php

namespace Tests\Feature\Newsroom;

use App\Models\ArticleSource;
use App\Models\Category;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Services\Newsroom\LicencePolicy;
use App\Services\Newsroom\RegistrableDomain;
use App\Services\Newsroom\TextChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Each server gate (ARCHITECTURE.md §4) passing and failing. SIMULATION: source reachability (G1) is answered by
 * Http::fake and DNS by a fake resolver; nothing here touches the internet.
 */
class EditorialGatesTest extends TestCase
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

    public function test_the_valid_package_passes_every_submission_gate(): void
    {
        $this->fakeWeb();
        $report = $this->gates->submissionReport($this->validPackage());
        $this->assertTrue($report['passed'], json_encode($report));
        $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5', 'G7', 'duplicate'], array_keys($report['gates']));
    }

    public function test_g1_refuses_fabricated_and_unsafe_source_addresses(): void
    {
        $this->fakeWeb();
        $cases = [
            'http://www.premiumtimesng.com/a' => 'only https',
            'https://203.0.113.7/report' => 'IP addresses',
            'https://[::1]/x' => 'IP addresses',
            'https://localhost/x' => 'private host',
            'https://intranet.corp/x' => 'private host',
            'https://user:pw@punchng.com/x' => 'user information',
            'https://punchng.com:8443/x' => 'standard https port',
            'https://news.example.com/made-up' => 'blocklist',
            'https://bit.ly/abc' => 'blocklist',
        ];
        foreach ($cases as $url => $expected) {
            $p = $this->validPackage();
            $p['sources'][0]['url'] = $url;
            $result = $this->gates->g1SourceAuthenticity($p);
            $this->assertFalse($result->pass, $url);
            $this->assertStringContainsString($expected, implode(' ', $result->reasons), $url);
        }
    }

    public function test_g1_counts_registrable_domains_not_hosts(): void
    {
        $this->fakeWeb();
        $p = $this->validPackage();
        $p['sources'][0]['url'] = 'https://www.punchng.com/a';
        $p['sources'][1]['url'] = 'https://punchng.com/b';
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertFalse($result->pass);
        $this->assertStringContainsString('1 distinct website', $result->reasons[0]);

        $this->assertSame('punchng.com', RegistrableDomain::of('www.punchng.com'));
        $this->assertSame('nbs.gov.ng', RegistrableDomain::of('www.nbs.gov.ng'));
        $this->assertSame('cbn.gov.ng', RegistrableDomain::of('cbn.gov.ng'));
        $this->assertSame('guardian.com.ng', RegistrableDomain::of('m.guardian.com.ng'));
        $this->assertSame('bbc.co.uk', RegistrableDomain::of('www.bbc.co.uk'));
        $this->assertSame('reuters.com', RegistrableDomain::of('www.reuters.com'));
        $this->assertNull(RegistrableDomain::of('gov.ng'));
        $this->assertNull(RegistrableDomain::of('10.0.0.1'));
    }

    public function test_simulated_g1_refuses_unreachable_and_privately_resolving_sources(): void
    {
        $this->fakeWeb(['https://nbs.gov.ng/*' => fn () => Http::response('Not found', 404, ['Content-Type' => 'text/html'])]);
        $result = $this->gates->g1SourceAuthenticity($this->validPackage());
        $this->assertFalse($result->pass);
        $this->assertSame(['source S2 could not be reached: HTTP 404'], $result->reasons);

        // A host name that resolves to a private address (DNS rebinding / SSRF) is never fetched.
        $sent = fn () => count(Http::recorded(fn ($request) => str_contains($request->url(), 'premiumtimesng')));
        $before = $sent();
        $this->dns['www.premiumtimesng.com'] = ['10.0.0.5'];
        $result = $this->gates->g1SourceAuthenticity($this->validPackage());
        $this->assertStringContainsString('source S1 could not be reached: host resolves to a non-public address', implode(' ', $result->reasons));
        $this->assertSame($before, $sent());
    }

    public function test_simulated_g1_grounds_each_excerpt_in_the_fetched_page(): void
    {
        $p = $this->validPackage();
        [$s1, $s2] = [$p['sources'][0]['excerpt'], $p['sources'][1]['excerpt']];
        // Http::fake keeps the first matching stub, so S2's stub is registered once and serves the current $answer.
        $answer = [$this->sourcePage('Inflation report for November from the National Bureau of Statistics.', $s1), 'text/html; charset=UTF-8'];
        $this->fakeWeb(['https://nbs.gov.ng/*' => function () use (&$answer) {
            return Http::response($answer[0], 200, ['Content-Type' => $answer[1]]);
        }]);

        // S2's page does not carry S2's excerpt (an invented or misattributed excerpt).
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertFalse($result->pass);
        $this->assertSame(['source S2: excerpt_not_found: the excerpt does not appear, word for word, in the text of the page'], $result->reasons);
        $this->assertSame(['S1' => 'found', 'S2' => 'excerpt_not_found'], $result->grounding);

        // Markup, entities, case, punctuation, non-breaking and zero-width spaces do not matter ...
        $answer[0] = '<html><head><title>CPI and inflation report November | NBS</title></head><body><div><p>HEADLINE&nbsp;inflation <b>eased</b> to 24.2&#8239;percent in&#x20;November,</p><p>the National Bureau of Statis'
            ."\u{200B}".'tics reported on Monday.</p></div></body></html>';
        $this->assertTrue($this->gates->g1SourceAuthenticity($p)->pass);

        // ... but text only inside a script, a style, a comment or an attribute is not visible, and words must be in order.
        foreach (['<script>var t = "'.$s2.'";</script>', '<style>/* '.$s2.' */</style>', '<!-- '.$s2.' -->', '<img alt="'.e($s2).'">',
            '<p>'.e(implode(' ', array_reverse(explode(' ', $s2)))).'</p>'] as $hidden) {
            $answer[0] = '<html><body><p>Statistics.</p>'.$hidden.'</body></html>';
            $this->assertSame(['S1' => 'found', 'S2' => 'excerpt_not_found'], $this->gates->g1SourceAuthenticity($p)->grounding, $hidden);
        }

        // A plain-text source is read as it is; a PDF cannot be checked.
        $answer = ['CPI and inflation report November. '.$s2, 'text/plain'];
        $this->assertTrue($this->gates->g1SourceAuthenticity($p)->pass);
        $answer = ['%PDF-1.7', 'application/pdf'];
        $this->assertSame(['source S2 could not be reached: pdf not supported'], $this->gates->g1SourceAuthenticity($p)->reasons);

        // At publication nothing is fetched: the grounding recorded at submission must show every excerpt found.
        $fetches = count(Http::recorded());
        $this->assertTrue($this->gates->g1SourceAuthenticity($p, false, ['S1' => 'found', 'S2' => 'found'])->pass);
        $this->assertSame(['source S2: excerpt_not_found at submission'], $this->gates->g1SourceAuthenticity($p, false, ['S1' => 'found', 'S2' => 'excerpt_not_found'])->reasons);
        $this->assertStringContainsString('no grounding was recorded', $this->gates->g1SourceAuthenticity($p, false, null)->reasons[0]);
        $this->assertSame($fetches, count(Http::recorded()));
    }

    public function test_simulated_g1_fetching_is_bounded(): void
    {
        $p = $this->validPackage();
        // At most 2 MB per page.
        $this->fakeWeb(['https://nbs.gov.ng/*' => fn () => Http::response(str_repeat('a', 2_000_001), 200, ['Content-Type' => 'text/html'])]);
        $this->assertSame(['source S2 could not be reached: response larger than 2000000 bytes'], $this->gates->g1SourceAuthenticity($p)->reasons);

        // One deadline for all the fetches of a package: a slow first source leaves no time for the second, which is
        // then not fetched at all. (Simulated: the fake answer moves the test clock 50 seconds.)
        $page = $this->sourcePage($p['sources'][0]['excerpt'], $p['sources'][1]['excerpt']);
        $this->fakeWeb(['https://www.premiumtimesng.com/*' => function () use ($page) {
            $this->travel(50)->seconds();

            return Http::response($page, 200, ['Content-Type' => 'text/html']);
        }]);
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertSame(['S1' => 'found', 'S2' => 'deadline_exceeded'], $result->grounding);
        $this->assertStringContainsString('deadline_exceeded', $result->reasons[0]);
        $this->assertCount(0, Http::recorded(fn ($request) => str_contains($request->url(), 'nbs.gov.ng')));
        $this->assertSame(45, config('newsroom_api.gates.fetch_deadline_seconds'));
        $this->assertSame(8, config('newsroom_api.gates.max_sources'));
    }

    /**
     * R2-16: the per-source time limit covers every redirect hop, not each request. (Simulated: each fake answer moves
     * the test clock 14 seconds.)
     */
    public function test_simulated_g1_time_limit_covers_every_redirect_hop(): void
    {
        $p = $this->validPackage();
        $page = $this->sourcePage($p['sources'][0]['excerpt'], $p['sources'][1]['excerpt']);
        $this->fakeWeb(['https://nbs.gov.ng/*' => function (Request $request) use ($page) {
            $this->travel(14)->seconds();
            $hop = preg_match('~/hop/(\d)$~', $request->url(), $m) === 1 ? (int) $m[1] : 0;

            return $hop < 3 ? Http::response('', 302, ['Location' => '/hop/'.($hop + 1)]) : Http::response($page, 200, ['Content-Type' => 'text/html']);
        }]);
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertSame(['S1' => 'found', 'S2' => 'unreachable'], $result->grounding);
        $this->assertSame(['source S2 could not be reached: time limit reached'], $result->reasons);
        // 15 s for the source: the first request (14 s) and the second (another 14 s) were sent, the third never was.
        $this->assertCount(2, Http::recorded(fn ($request) => str_contains($request->url(), 'nbs.gov.ng')));
    }

    /** R2-16: a slow DNS answer counts against the same limit. (Simulated: the fake resolver moves the clock 20 seconds.) */
    public function test_simulated_g1_time_limit_covers_dns(): void
    {
        $this->app->instance(SafeFetcher::class, new SafeFetcher(function (string $host) {
            if ($host === 'nbs.gov.ng') {
                $this->travel(20)->seconds();
            }

            return ['93.184.216.34'];
        }));
        $this->fakeWeb();
        $result = app(EditorialGates::class)->g1SourceAuthenticity($this->validPackage());
        $this->assertSame(['S1' => 'found', 'S2' => 'unreachable'], $result->grounding);
        $this->assertSame(['source S2 could not be reached: time limit reached'], $result->reasons);
        $this->assertCount(0, Http::recorded(fn ($request) => str_contains($request->url(), 'nbs.gov.ng')));
    }

    /**
     * R2-5, R2-15: a source is the website its address leads to. A redirect to another website (a shortener in front of
     * the other source's site, or of a blocklisted one) is refused; a redirect inside the source's own website is fine.
     */
    public function test_simulated_g1_checks_where_a_redirect_ends(): void
    {
        $target = 'https://www.premiumtimesng.com/business/other-story';
        $this->fakeWeb([
            'https://is.gd/*' => function () use (&$target) {
                return Http::response('', 301, ['Location' => $target]);
            },
            'https://nbs.gov.ng/news/old-address' => fn () => Http::response('', 301, ['Location' => 'https://www.nbs.gov.ng/news/inflation-november']),
        ]);
        $p = $this->validPackage();
        $p['sources'][1]['url'] = 'https://is.gd/xyz';

        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertFalse($result->pass);
        $this->assertSame(['S1' => 'found', 'S2' => 'redirected_elsewhere'], $result->grounding);
        $this->assertSame(['source S2: redirected_elsewhere: the address leads to premiumtimesng.com; cite the page on its own website'], $result->reasons);

        $target = 'https://pastebin.com/raw/X';
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertSame(['S1' => 'found', 'S2' => 'redirected_elsewhere'], $result->grounding);
        $this->assertStringContainsString('leads to pastebin.com', $result->reasons[0]);

        $p['sources'][1]['url'] = 'https://nbs.gov.ng/news/old-address';
        $result = $this->gates->g1SourceAuthenticity($p);
        $this->assertTrue($result->pass, implode(' ', $result->reasons));
        $this->assertSame(['S1' => 'found', 'S2' => 'found'], $result->grounding);
    }

    /** R2-63: an archive, cache or translation-proxy copy of a page is not a second independent website. */
    public function test_g1_refuses_archive_cache_and_translation_copies_as_sources(): void
    {
        $this->fakeWeb();
        $cases = [
            'https://web.archive.org/web/2026/https://punchng.com/a' => 'archive.org',
            'https://archive.ph/abcde' => 'archive.ph',
            'https://punchng-com.translate.goog/a?_x_tr_sl=auto' => 'translate.goog',
            'https://punchng-com.cdn.ampproject.org/c/s/punchng.com/a' => 'ampproject.org',
            'https://webcache.googleusercontent.com/search?q=cache:punchng.com/a' => 'googleusercontent.com',
        ];
        foreach ($cases as $url => $host) {
            $p = $this->validPackage();
            $p['sources'][1]['url'] = $url;
            $result = $this->gates->g1SourceAuthenticity($p);
            $this->assertFalse($result->pass, $url);
            $this->assertStringContainsString('source S2: the website '.$host.' serves copies of other websites\' pages', implode(' ', $result->reasons), $url);
        }
    }

    /**
     * Repair batch A: any host that carries another page's address in its own (a reader proxy such as
     * r.jina.ai/https://..., a translation or "unpaywall" service) serves a copy, whether or not it is on copy_hosts;
     * an outlet's own address is not refused for a word like "https" in its path. Simulated web (fakeWeb), no network.
     */
    public function test_simulated_g1_refuses_any_address_that_carries_another_address(): void
    {
        $this->fakeWeb();
        foreach ([
            'https://reader.example-proxy.ng/https://punchng.com/a',
            'https://reader.example-proxy.ng/https:/punchng.com/a',
            'https://reader.example-proxy.ng/HTTP://punchng.com/a',
            'https://translate.google.com/translate?sl=auto&u=https%3A%2F%2Fpunchng.com%2Fa',
            'https://unwall.example-proxy.ng/proxy?q=https%253A%252F%252Fpunchng.com%252Fa',
        ] as $url) {
            $p = $this->validPackage();
            $p['sources'][1]['url'] = $url;
            $result = $this->gates->g1SourceAuthenticity($p);
            $this->assertFalse($result->pass, $url);
            $this->assertStringContainsString('source S2: the address carries another address', implode(' ', $result->reasons), $url);
        }
        // r.jina.ai also reads an address without its scheme: it is a copy host.
        foreach (['https://r.jina.ai/https://punchng.com/a', 'https://r.jina.ai/punchng.com/a'] as $url) {
            $p = $this->validPackage();
            $p['sources'][1]['url'] = $url;
            $this->assertStringContainsString('source S2: the website r.jina.ai serves copies', implode(' ', $this->gates->g1SourceAuthenticity($p)->reasons), $url);
        }

        // An honest address with "https" or "http" as words in it is still accepted (fetched from the simulated web).
        $p = $this->validPackage();
        $p['sources'][1]['url'] = 'https://nbs.gov.ng/news/https-and-http-explained/inflation-november';
        $this->assertSame([], $this->gates->g1SourceAuthenticity($p)->reasons);
    }

    /**
     * Repair batch A (R2-64 follow-up): a block quote that has a quoted span inside is still read as a quotation of
     * the speaker, so its unquoted statements are checked too, except a sentence that is an attribution ("..., the
     * committee said"). No network: G5 reads only the package.
     */
    public function test_g5_unquoted_words_of_a_block_quote_with_a_quotation_inside_are_checked(): void
    {
        $reasons = fn (string $extra) => implode(' | ', $this->gates->g5Rights($this->validPackage(['body' => self::BODY."\n\n".$extra]))->reasons);
        // The quoted span is S1 excerpt words; the rest of the block is invented.
        $invented = "> We will arrest the governor before Christmas, and \"raised its benchmark interest rate\".\n>\n> — Police spokesperson Muyiwa Adejobi";
        $this->assertStringContainsString('not a declared quote or in a source excerpt: "We will arrest the governor before Christmas', $reasons($invented));
        $this->assertStringContainsString('"We will arrest the governor before Christmas', $reasons("> \"raised its benchmark interest rate\". We will arrest the governor before Christmas."));

        // Honest block quotes: the quoted span with an attribution sentence, or with an attribution line.
        $this->assertSame('', $reasons('> "raised its benchmark interest rate", the monetary policy committee said on Tuesday.'));
        $this->assertSame('', $reasons("> \"raised its benchmark interest rate\"\n>\n> — the monetary policy committee"));
        $this->assertSame('', $reasons('> According to the committee, it "raised its benchmark interest rate".'));
    }

    /** R2-42, R2-68: feeds are grounding sources; CDATA and entity-escaped HTML are read as the text they carry. */
    public function test_simulated_g1_grounds_excerpts_in_rss_and_atom_feeds(): void
    {
        $p = $this->validPackage();
        $p['sources'][1]['url'] = 'https://nbs.gov.ng/feed';
        $s2 = $p['sources'][1]['excerpt'];
        $answer = ['', 'application/rss+xml; charset=UTF-8'];
        $this->fakeWeb(['https://nbs.gov.ng/*' => function () use (&$answer) {
            return Http::response($answer[0], 200, ['Content-Type' => $answer[1]]);
        }]);
        $rss = fn (string $description) => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>NBS</title><item>'
            .'<title>CPI and inflation report November</title><link>https://nbs.gov.ng/news/cpi</link><description>'.$description.'</description></item></channel></rss>';
        $html = '<p>Headline inflation eased to 24.2 percent in November, the <a href="https://nbs.gov.ng/cpi">National Bureau of Statistics</a> reported on Monday.</p>';
        $grounding = fn () => $this->gates->g1SourceAuthenticity($p)->grounding;

        foreach (['CDATA text' => '<![CDATA['.$s2.']]>', 'CDATA HTML' => '<![CDATA['.$html.']]>', 'escaped HTML' => e($html)] as $name => $description) {
            $answer[0] = $rss($description);
            $this->assertSame(['S1' => 'found', 'S2' => 'found'], $grounding(), $name);
        }
        $answer = ['<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><title>CPI and inflation report November</title><content type="html">'
            .e($html).'</content></entry></feed>', 'application/atom+xml'];
        $this->assertSame(['S1' => 'found', 'S2' => 'found'], $grounding());

        // Text only inside an escaped script or an attribute is still not visible.
        $answer = [$rss(e('<p>Statistics.</p><script>var t = "'.$s2.'";</script>')), 'application/rss+xml'];
        $this->assertSame(['S1' => 'found', 'S2' => 'excerpt_not_found'], $grounding());
        $answer = [$rss('<![CDATA[<img alt="'.$s2.'">]]>'), 'application/rss+xml'];
        $this->assertSame(['S1' => 'found', 'S2' => 'excerpt_not_found'], $grounding());
    }

    public function test_g1_reachability_can_be_switched_off(): void
    {
        config(['newsroom_api.gates.check_reachability' => false]);
        Http::fake();
        $this->assertTrue($this->gates->g1SourceAuthenticity($this->validPackage())->pass);
        Http::assertNothingSent();
    }

    public function test_g2_refuses_future_and_outdated_events(): void
    {
        $this->assertTrue($this->gates->g2Dates($this->validPackage())->pass);
        $this->assertFalse($this->gates->g2Dates($this->validPackage(['event_date' => now()->addDay()->toIso8601String()]))->pass);
        $old = $this->gates->g2Dates($this->validPackage(['event_date' => now()->subHours(80)->toIso8601String()]));
        $this->assertFalse($old->pass);
        $this->assertStringContainsString('too old for a news story', $old->reasons[0]);
        // The same event may still be covered as analysis.
        $this->assertTrue($this->gates->g2Dates($this->validPackage(['event_date' => now()->subHours(80)->toIso8601String(), 'kind' => 'analysis']))->pass);
        $this->assertFalse($this->gates->g2Dates($this->validPackage(['event_date' => 'not a date']))->pass);
        $p = $this->validPackage();
        $p['sources'][0]['published_at'] = now()->addDays(2)->toIso8601String();
        $this->assertSame(['source S1: published_at is in the future'], $this->gates->g2Dates($p)->reasons);
    }

    public function test_g2_a_news_story_needs_a_source_published_in_the_last_72_hours(): void
    {
        $stale = $this->validPackage();
        $stale['sources'][0]['published_at'] = now()->subHours(73)->toIso8601String();
        $stale['sources'][1]['published_at'] = now()->subDays(5)->toIso8601String();
        $result = $this->gates->g2Dates($stale);
        $this->assertFalse($result->pass);
        $this->assertStringContainsString('at least one source published within the last 72 hours', $result->reasons[0]);

        // Sources without a publication date do not count.
        $undated = $this->validPackage();
        unset($undated['sources'][0]['published_at']);
        $undated['sources'][1]['published_at'] = null;
        $this->assertFalse($this->gates->g2Dates($undated)->pass);

        // One fresh source is enough; analysis and explainers may rest on older sources.
        $stale['sources'][1]['published_at'] = now()->subHours(71)->toIso8601String();
        $this->assertTrue($this->gates->g2Dates($stale)->pass);
        $this->assertTrue($this->gates->g2Dates(['kind' => 'analysis'] + $undated)->pass);
    }

    public function test_g3_consequential_claims_need_two_independent_websites(): void
    {
        $this->assertTrue($this->gates->g3Corroboration($this->validPackage())->pass);
        $p = $this->validPackage();
        $p['claims'][0]['source_ids'] = ['S1'];
        $result = $this->gates->g3Corroboration($p);
        $this->assertFalse($result->pass);
        $this->assertStringContainsString('claim C1 is consequential', $result->reasons[0]);
        // Two pages of the same website are not corroboration.
        $p = $this->validPackage();
        $p['sources'][1]['url'] = 'https://premiumtimesng.com/other-page';
        $this->assertFalse($this->gates->g3Corroboration($p)->pass);
    }

    public function test_g4_traceability(): void
    {
        $this->assertTrue($this->gates->g4Traceability($this->validPackage())->pass);

        $p = $this->validPackage();
        $p['claims'][1]['source_ids'] = ['S9'];
        $this->assertStringContainsString('cites source "S9", which is not in the package', implode(' ', $this->gates->g4Traceability($p)->reasons));

        $p = $this->validPackage();
        $p['sources'][0]['excerpt'] = implode(' ', array_fill(0, 26, 'word'));
        $this->assertStringContainsString('excerpt has 26 words', implode(' ', $this->gates->g4Traceability($p)->reasons));

        $this->assertStringContainsString('the package lists no claims', implode(' ', $this->gates->g4Traceability($this->validPackage(['claims' => []]))->reasons));

        // A figure the excerpts do not contain (an invented number) fails, in digits or in words, and so does a vague quantity.
        foreach (['The bank also set aside N4.5bn for small lenders.', 'Officials said twelve banks were affected.', 'Thousands of traders protested.'] as $sentence) {
            $result = $this->gates->g4Traceability($this->validPackage(['body' => self::BODY."\n\n".$sentence]));
            $this->assertFalse($result->pass, $sentence);
            $this->assertStringContainsString('not found in any source excerpt', $result->reasons[0]);
        }
    }

    public function test_g4_ignores_link_addresses_and_the_closing_lines_but_not_hidden_figures(): void
    {
        // Numbers inside link addresses, bare URLs, the "Sources:" line and the AI disclosure line are not story figures.
        $closing = self::BODY."\n\nThe full [statement](https://www.cbn.gov.ng/mpc/2025/communique-301.pdf) is online at https://cbn.gov.ng/rates/2025-12-09/mpc-99 for readers."
            ."\n\nSources: [Premium Times](https://www.premiumtimesng.com/business/2025/12/10/cbn-raises-rate-778.html), [NBS](https://nbs.gov.ng/news/inflation-november)"
            ."\n\nThis report was prepared with AI assistance and checked against the sources listed.";
        $result = $this->gates->g4Traceability($this->validPackage(['body' => $closing]));
        $this->assertTrue($result->pass, implode(' | ', $result->reasons));

        // A figure in the link text still counts. (A year that is in the package's own dates, the event date or a
        // source's publication date, is backed by them; 2031 is not.)
        $this->assertFalse($this->gates->g4Traceability($this->validPackage(['body' => self::BODY."\n\nRead the [2031 budget plan](https://nbs.gov.ng/news/inflation-november)."]))->pass);

        // Hyphenated scales read like spaced ones.
        $p = $this->validPackage(['body' => self::BODY."\n\nThe bank also set aside N4.5-billion for small lenders and a 5-billion naira fund."]);
        $p['sources'][0]['excerpt'] = 'Rate raised to 27.5 per cent; N4.5 billion set aside for small lenders, plus a 5 billion naira fund.';
        $this->assertTrue($this->gates->g4Traceability($p)->pass, implode(' | ', $this->gates->g4Traceability($p)->reasons));
        $p['sources'][0]['excerpt'] = 'Rate raised to 27.5 per cent; N2 trillion set aside for small lenders.';
        $p['body'] = self::BODY."\n\nThe bank also set aside N2-trillion for small lenders.";
        $this->assertTrue($this->gates->g4Traceability($p)->pass);
        $p['body'] = self::BODY."\n\nThe bank also set aside N3-trillion for small lenders.";
        $this->assertFalse($this->gates->g4Traceability($p)->pass);

        // Figures written in other digits, or broken up by invisible characters, are still checked.
        foreach (["Officials said \u{0665}\u{0660} people were hurt.", "Officials said \u{FF15}\u{FF10} people were hurt.", "Officials said 5\u{200B}0 people were hurt.",
            "Officials said 5\u{00AD}0 people were hurt."] as $sentence) {
            $result = $this->gates->g4Traceability($this->validPackage(['body' => self::BODY."\n\n".$sentence]));
            $this->assertFalse($result->pass, $sentence);
            $this->assertStringContainsString('"50"', $result->reasons[0], $sentence);
        }
    }

    public function test_g5_copy_run_and_quotes(): void
    {
        $this->assertTrue($this->gates->g5Rights($this->validPackage())->pass);

        $copied = $this->validPackage(['body' => self::BODY."\n\nThe Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday."]);
        $result = $this->gates->g5Rights($copied);
        $this->assertFalse($result->pass);
        $this->assertStringContainsString('12 or more consecutive words copied', $result->reasons[0]);

        // A declared quote attributed to a speaker is allowed (and exempt from the copy check).
        $quote = ['text' => 'raised its benchmark interest rate', 'source_id' => 'S1', 'speaker' => 'Monetary policy committee'];
        $ok = $this->validPackage(['quotes' => [$quote], 'body' => self::BODY."\n\nThe committee said it \"raised its benchmark interest rate\" after the meeting."]);
        $this->assertTrue($this->gates->g5Rights($ok)->pass, json_encode($this->gates->g5Rights($ok)->reasons));

        $reasons = fn (array $p) => implode(' | ', $this->gates->g5Rights($p)->reasons);
        $this->assertStringContainsString('quoted 2 times', $reasons($this->validPackage(['quotes' => [$quote, $quote]])));
        $this->assertStringContainsString('is not in the excerpt of source S1', $reasons($this->validPackage(['quotes' => [['text' => 'we will cut rates soon', 'source_id' => 'S1', 'speaker' => 'Governor']]])));
        $long = ['text' => 'The Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday', 'source_id' => 'S1', 'speaker' => 'MPC'];
        $this->assertStringContainsString('quotes must be under 15 words', $reasons($this->validPackage(['quotes' => [$long]])));
        $this->assertStringContainsString('not a declared quote', $reasons($this->validPackage(['body' => self::BODY."\n\nThe governor said \"we will cut rates soon\" in Abuja."])));
    }

    public function test_g5_lists_every_copied_run_with_its_source_and_text(): void
    {
        $fromS1 = 'The Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday.';
        $fromS2 = 'Headline inflation eased to 24.2 percent in November, the National Bureau of Statistics reported on Monday.';
        $prefix = '12 or more consecutive words copied from a source: "';

        // Two copied sentences from two sources: both are named in one report, so one revision can fix both.
        $result = $this->gates->g5Rights($this->validPackage(['body' => self::BODY."\n\n".$fromS1."\n\n".$fromS2]));
        $this->assertFalse($result->pass);
        $this->assertSame([
            $prefix.'the central bank of nigeria raised its benchmark interest rate to 27 5 per cent on tuesday" (source S1, in the body)',
            $prefix.'headline inflation eased to 24 2 percent in november the national bureau of statistics reported on monday" (source S2, in the body)',
        ], $result->reasons);

        // The headline and summary are read too, each run named with its text; a whole copied sentence is one run.
        $headline = $this->gates->g5Rights($this->validPackage(['headline' => 'Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday']));
        $this->assertSame([$prefix.'bank of nigeria raised its benchmark interest rate to 27 5 per cent on tuesday" (source S1, in the headline)'], $headline->reasons);

        // An attributed quotation stays exempt even when it is 12 or more words of an excerpt; without a speech word it is copying.
        $quote = ['text' => 'of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday', 'source_id' => 'S1', 'speaker' => 'Monetary policy committee'];
        $quoted = '"of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday"';
        $attributed = $this->gates->g5Rights($this->validPackage(['quotes' => [$quote], 'body' => self::BODY."\n\nThe committee said the Bank ".$quoted.' after the meeting.']));
        $this->assertTrue($attributed->pass, json_encode($attributed->reasons));
        $unattributed = $this->gates->g5Rights($this->validPackage(['quotes' => [$quote], 'body' => self::BODY."\n\nThe headline about the Bank ".$quoted.' came after the meeting.']));
        $this->assertSame([$prefix.'bank of nigeria raised its benchmark interest rate to 27 5 per cent on tuesday" (source S1, in the body)'], $unattributed->reasons);

        // The same run twice is named once with how often; a run stitched across two excerpts names both; a long run is cut with "...".
        $twice = $this->gates->g5Rights($this->validPackage(['body' => self::BODY."\n\n".$fromS1."\n\nAgain: ".$fromS1]))->reasons;
        $this->assertStringEndsWith('(source S1, twice in the body)', $twice[0]);
        $this->assertCount(1, $twice);
        $sources = $this->validPackage()['sources'];
        $sources[1]['excerpt'] = 'interest rate to 27.5 per cent on Tuesday, the monetary policy committee said after a two-day meeting in Abuja.';
        $stitched = $this->gates->g5Rights($this->validPackage(['sources' => $sources, 'body' => self::BODY."\n\nThe Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday, the monetary policy committee said after a two-day meeting in Abuja."]))->reasons;
        $this->assertCount(1, $stitched);
        $this->assertStringEndsWith('(sources S1 and S2, in the body)', $stitched[0]);
        $long = str_repeat('alpha beta gamma delta epsilon zeta eta theta iota kappa lambda mu ', 4);
        $sources[1]['excerpt'] = $long;
        $cut = $this->gates->g5Rights($this->validPackage(['sources' => $sources, 'body' => self::BODY."\n\n".$long]))->reasons;
        $this->assertStringContainsString('...", (source S2, in the body)', str_replace('..."', '...",', $cut[0]));

        // At most copy_runs_listed runs are listed, then how many more there are.
        config(['newsroom_api.gates.copy_runs_listed' => 1]);
        $capped = $this->gates->g5Rights($this->validPackage(['body' => self::BODY."\n\n".$fromS1."\n\n".$fromS2]))->reasons;
        $this->assertCount(2, $capped);
        $this->assertStringContainsString('(source S1, in the body)', $capped[0]);
        $this->assertStringStartsWith('and 1 more runs of 12 or more consecutive words copied', $capped[1]);
    }

    public function test_copied_runs_finds_every_run_exactly_where_copied_run_finds_one(): void
    {
        $sources = ['S1' => 'a b c d e f g h i j k l m n', 'S2' => 'one two three four five six seven eight nine ten eleven twelve'];
        $runs = TextChecks::copiedRuns(['body' => 'x a b c d e f g h i j k l m n y. Then one two three four five six seven eight nine ten eleven twelve.'], $sources, 12);
        $this->assertSame([
            ['words' => 'a b c d e f g h i j k l m n', 'text' => 'body', 'sources' => ['S1'], 'count' => 1],
            ['words' => 'one two three four five six seven eight nine ten eleven twelve', 'text' => 'body', 'sources' => ['S2'], 'count' => 1],
        ], $runs);
        // Numeric source ids come back as strings.
        $this->assertSame(['7'], TextChecks::copiedRuns(['body' => 'a b c d e f g h i j k l'], ['7' => 'a b c d e f g h i j k l'], 12)[0]['sources']);

        // The same reading as copiedRun(): nothing when it finds nothing, and its run starts the first listed run.
        foreach (['He said "a b c d e f g h i j k l" today.', 'a b c d e f g h i j k', 'x a b c d e f g h i j k l y'] as $text) {
            $first = TextChecks::copiedRun([$text], array_values($sources), 12);
            $all = TextChecks::copiedRuns(['body' => $text], $sources, 12);
            $this->assertSame($first === null, $all === [], $text);
            if ($first !== null) {
                $this->assertStringStartsWith($first, $all[0]['words']);
            }
        }
        // The same copied run in two texts is named once per text.
        $this->assertCount(2, TextChecks::copiedRuns(['headline' => 'a b c d e f g h i j k l', 'summary' => 'a b c d e f g h i j k l'], $sources, 12));
    }

    public function test_g5_quote_rules_cover_every_quote_style_and_the_headline_and_summary(): void
    {
        $reasons = fn (array $p) => implode(' | ', $this->gates->g5Rights($this->validPackage($p))->reasons);
        $invented = 'we will cut interest rates again soon';

        // Every quotation style, in the body, the headline or the summary, must be a declared quote or in an excerpt.
        foreach (['"%s"', '“%s”', '„%s“', '«%s»', '« %s »', '‘%s’', "'%s'"] as $style) {
            $quoted = sprintf($style, $invented);
            $this->assertStringContainsString('not a declared quote', $reasons(['body' => self::BODY."\n\nThe governor said ".$quoted.' in Abuja.']), $style);
            $this->assertStringContainsString('the headline quotes', $reasons(['headline' => 'CBN governor: '.$quoted]), $style);
            $this->assertStringContainsString('the summary quotes', $reasons(['summary' => 'The governor told reporters '.$quoted.' as the committee raised the benchmark rate.']), $style);
        }
        // Apostrophes and short single-quoted terms are not quotations.
        $this->assertTrue($this->gates->g5Rights($this->validPackage(['body' => self::BODY."\n\nNigeria's central bank and the farmers' union disagree about the 'tight policy' stance."]))->pass);
        $this->assertSame(["Nigeria's best days are ahead"], TextChecks::quotations("He said 'Nigeria's best days are ahead' today."));
        $this->assertSame(['Nigeria’s best days are ahead'], TextChecks::quotations('He said ‘Nigeria’s best days are ahead’ today.'));

        // A quoted span from a source excerpt is allowed, and counts as that source's one quote.
        $fromExcerpt = 'raised its benchmark interest rate';
        $this->assertTrue($this->gates->g5Rights($this->validPackage(['headline' => 'CBN “raised its benchmark interest rate” to 27.5 per cent']))->pass);
        $declared = ['text' => 'eased to 24.2 percent in November', 'source_id' => 'S2', 'speaker' => 'NBS'];
        $this->assertTrue($this->gates->g5Rights($this->validPackage(['quotes' => [$declared], 'body' => self::BODY."\n\nThe bureau said prices «eased to 24.2 percent» and the bank “".$fromExcerpt."”."]))->pass);
        $twice = ['quotes' => [['text' => 'the monetary policy committee said', 'source_id' => 'S1', 'speaker' => 'CBN']], 'body' => self::BODY."\n\nThe bank said it “".$fromExcerpt."”."];
        $this->assertStringContainsString('source S1 is quoted 2 times', $reasons($twice));

        // Every quoted span is under 15 words, wherever it is.
        $long = '"The Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday"';
        $this->assertStringContainsString('quotes must be under 15 words', $reasons(['summary' => 'The committee said '.$long.' after its meeting in Abuja this week.']));
    }

    public function test_g7_checks_every_link_the_renderer_produces(): void
    {
        config(['app.url' => 'https://thenaijamirror.com']);
        $reasons = fn (string $extra) => implode(' | ', $this->gates->g7Metadata($this->validPackage(['body' => self::BODY."\n\n".$extra]))->reasons);

        // Allowed: the package's sources (www, utm_* and a trailing slash do not matter) and this site.
        foreach (['Read [the report](https://www.nbs.gov.ng/news/inflation-november/?utm_source=x).',
            'See [our politics desk](https://thenaijamirror.com/politics) and [the archive](https://www.thenaijamirror.com/archive).',
            'See [an earlier story](/business/cbn-holds-rate).',
            "See [the report][nbs].\n\n[nbs]: https://nbs.gov.ng/news/inflation-november"] as $allowed) {
            $this->assertSame('', $reasons($allowed), $allowed);
        }

        // Refused: script and data addresses (also entity-encoded or as a reference), other sites in any link form,
        // protocol-relative and http addresses, other schemes and empty links.
        foreach (['[x](javascript:alert(1))' => 'script or data address', '[x](data:text/html;base64,PHNjcmlwdD4=)' => 'script or data address',
            '[x](&#106;avascript:alert(1))' => 'without a usable address', '[x](JAVASCRIPT:alert(1))' => 'script or data address',
            "[x][evil]\n\n[evil]: javascript:alert(1)" => 'script or data address',
            '[x](https://spam.example.net/buy)' => 'not one of the sources or this site', "[x][s]\n\n[s]: https://spam.example.net/buy" => 'not one of the sources',
            '<https://spam.example.net/buy>' => 'not one of the sources', '[x](//spam.example.net/buy)' => 'not one of the sources',
            '[x](http://nbs.gov.ng/news/inflation-november)' => 'not one of the sources', '[x](mailto:desk@spam.example.net)' => 'not one of the sources',
            '[x](https://thenaijamirror.com.spam.example.net/)' => 'not one of the sources', '[x](https://user@thenaijamirror.com/)' => 'not one of the sources',
            '[x]()' => 'without a usable address', '[x [y](https://spam.example.net/)](https://nbs.gov.ng/news/inflation-november)' => 'not one of the sources'] as $link => $why) {
            $this->assertStringContainsString($why, $reasons($link), $link);
        }
    }

    public function test_g5_image_licence_and_ownership(): void
    {
        $nc = $this->media(['license' => 'CC BY-NC 4.0']);
        $this->assertStringContainsString('licence is not allowed: CC BY-NC 4.0', implode(' ', $this->gates->g5Rights($this->validPackage(['image_media_id' => $nc->id]))->reasons));
        $unknown = $this->media(['license' => '']);
        $this->assertStringContainsString('licence is not allowed: unknown', implode(' ', $this->gates->g5Rights($this->validPackage(['image_media_id' => $unknown->id]))->reasons));
        $noAlt = $this->media(['alt' => null]);
        $this->assertStringContainsString('no alt text', implode(' ', $this->gates->g5Rights($this->validPackage(['image_media_id' => $noAlt->id]))->reasons));
        $human = $this->media(['uploaded_by' => $this->staff()->id]);
        $this->assertStringContainsString('not one this desk submitted', implode(' ', $this->gates->g5Rights($this->validPackage(['image_media_id' => $human->id]))->reasons));
        $good = $this->media([]);
        $this->assertTrue($this->gates->g5Rights($this->gates->withCover($this->validPackage(['image_media_id' => $good->id])))->pass);

        foreach (['CC0', 'CC0 1.0', 'Public domain', 'CC BY 4.0', 'CC BY-SA 4.0', 'CC BY-SA 3.0 IGO', 'CC BY 2.0', 'cc-by-sa-4.0'] as $ok) {
            $this->assertTrue(LicencePolicy::accepts($ok), $ok);
        }
        foreach (['CC BY-NC 4.0', 'CC BY-ND 4.0', 'CC BY-NC-SA 2.0', 'CC BY-NC-ND 3.0', 'All rights reserved', 'Fair use', '', null, 'GFDL', 'CC BY-XYZ', 'CC BY 4.0 and more'] as $bad) {
            $this->assertFalse(LicencePolicy::accepts($bad), (string) $bad);
        }
    }

    public function test_g6_needs_three_different_tokens(): void
    {
        $this->fakeWeb();
        $package = \App\Models\NewsroomPackage::query()->findOrFail($this->verifiedPackage());
        $this->assertSame($this->verifyToken->id, $package->verified_by_token_id);

        $this->assertTrue($this->gates->g6Verification($package, $this->publishToken->id)->pass);
        $this->assertContains('the verifying token may not publish the package it verified', $this->gates->g6Verification($package, $this->verifyToken->id)->reasons);
        $this->assertContains('the submitting token may not publish its own package', $this->gates->g6Verification($package, $this->researchToken->id)->reasons);
    }

    public function test_g7_metadata(): void
    {
        $this->assertTrue($this->gates->g7Metadata($this->validPackage())->pass);
        $reasons = fn (array $p) => implode(' | ', $this->gates->g7Metadata($this->validPackage($p))->reasons);

        $this->assertStringContainsString('headline has 9 characters', $reasons(['headline' => 'Too short']));
        $this->assertStringContainsString('the summary has', $reasons(['summary' => str_repeat('a', 201)]));
        $this->assertStringContainsString('section "made-up" does not exist', $reasons(['section' => 'made-up']));
        $this->assertStringContainsString('its headline must start with "Editorial:"', $reasons(['kind' => 'opinion']));
        $this->assertStringContainsString('kind must be one of', $reasons(['kind' => 'fact-check']));
        $this->assertStringContainsString('lower-case letters', $reasons(['slug' => 'Not A Slug']));
        $this->assertStringContainsString('the body has', $reasons(['body' => 'Too short a body.']));
        $this->assertStringContainsString('may not embed', $reasons(['body' => self::BODY."\n\n![x](media:3)"]));
        $this->assertStringContainsString('may not embed', $reasons(['body' => self::BODY."\n\n[chart:4]"]));
        $this->assertStringContainsString('not one of the sources', $reasons(['body' => self::BODY."\n\nRead [more](https://spam.example.net/buy)."]));
        $this->assertTrue($this->gates->g7Metadata($this->validPackage(['body' => self::BODY."\n\nRead [the report](https://nbs.gov.ng/news/inflation-november)."]))->pass);

        // A slug used now, or earlier, by another story is refused.
        $story = $this->published($this->staff(), null, ['slug' => 'taken-slug']);
        $this->assertStringContainsString('is used (now or earlier)', $reasons(['slug' => 'taken-slug']));
        DB::table('article_slug_history')->insert(['article_id' => $story->id, 'slug' => 'old-slug', 'created_at' => now()]);
        $this->assertStringContainsString('is used (now or earlier)', $reasons(['slug' => 'old-slug']));
        $this->assertTrue($this->gates->g7Metadata($this->validPackage(['slug' => 'cbn-raises-benchmark-rate']))->pass);
    }

    public function test_duplicates_by_headline_or_shared_sources(): void
    {
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);

        $this->published($this->staff(), null, ['title' => 'Central Bank of Nigeria raises benchmark rate to 27.5 per cent', 'slug' => 'cbn-rate']);
        $result = $this->gates->duplicates($this->validPackage());
        $this->assertFalse($result->pass);
        $this->assertStringContainsString('looks like a duplicate of story', $result->reasons[0]);

        $other = $this->published($this->staff(), null, ['title' => 'Something else entirely about football', 'slug' => 'football']);
        ArticleSource::query()->create(['article_id' => $other->id, 'title' => 'x', 'url' => 'https://premiumtimesng.com/business/cbn-raises-rate.html/?utm_source=x', 'source_type' => 'media', 'position' => 1]);
        ArticleSource::query()->create(['article_id' => $other->id, 'title' => 'y', 'url' => 'https://nbs.gov.ng/news/inflation-november', 'source_type' => 'official', 'position' => 2]);
        $result = $this->gates->duplicates($this->validPackage(['headline' => 'A completely unrelated headline about the weather in Kano']));
        $this->assertStringContainsString('#'.$other->id, implode(' ', $result->reasons));

        // Stories older than the window do not count.
        $this->travel(15)->days();
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);
    }

    public function test_duplicates_count_only_recent_public_stories_and_open_packages(): void
    {
        $title = 'Central Bank of Nigeria raises benchmark rate to 27.5 per cent';
        // Drafts, stories in review and archived stories do not block a package; a published or scheduled one does.
        foreach (['draft', 'review', 'archived'] as $status) {
            $this->published($this->staff(), null, ['title' => $title, 'slug' => 'cbn-'.$status, 'status' => $status]);
        }
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);
        $scheduled = $this->published($this->staff(), null, ['title' => $title, 'slug' => 'cbn-scheduled', 'status' => 'scheduled', 'publish_at' => now()->addDay()]);
        $this->assertStringContainsString('story #'.$scheduled->id, $this->gates->duplicates($this->validPackage())->reasons[0]);
        $scheduled->forceFill(['status' => 'draft'])->save();

        // A story counts by its publication time, not when its record was created.
        $old = $this->published($this->staff(), null, ['title' => $title, 'slug' => 'cbn-old', 'publish_at' => now()->subDays(15)]);
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);
        $old->forceFill(['publish_at' => now()->subDays(13)])->save();
        $this->assertFalse($this->gates->duplicates($this->validPackage())->pass);
        $old->forceFill(['publish_at' => now()->subDays(15)])->save();

        // Packages: refused and published ones never count; open ones (review included) for 48 hours.
        $package = NewsroomPackage::query()->create(['newsroom_token_id' => $this->researchToken->id, 'status' => NewsroomPackage::REFUSED,
            'content_hash' => str_repeat('a', 64), 'payload' => $this->validPackage(), 'gate_report' => []]);
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);
        foreach ([NewsroomPackage::SUBMITTED, NewsroomPackage::VERIFIED, NewsroomPackage::HELD, NewsroomPackage::REVIEW] as $status) {
            $package->forceFill(['status' => $status])->save();
            $this->assertStringContainsString('package #'.$package->id, implode(' ', $this->gates->duplicates($this->validPackage())->reasons), $status);
        }
        $package->forceFill(['status' => NewsroomPackage::PUBLISHED])->save();
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);
        $package->forceFill(['status' => NewsroomPackage::SUBMITTED, 'created_at' => now()->subHours(49)])->save();
        $this->assertTrue($this->gates->duplicates($this->validPackage())->pass);
    }

    public function test_source_addresses_are_compared_without_tracking_parameters(): void
    {
        $base = 'https://premiumtimesng.com/business/cbn-rate.html';
        foreach (['https://WWW.PremiumTimesNG.com/business/cbn-rate.html/', 'https://premiumtimesng.com/business/cbn-rate.html#comments',
            'https://premiumtimesng.com/business/cbn-rate.html?utm_source=x&UTM_Medium=y&fbclid=1&gclid=2&mc_cid=3&mc_eid=4&ref=home&ref_src=twsrc&amp=1',
            'https://premiumtimesng.com/business/cbn-rate.html?outputType=amp'] as $variant) {
            $this->assertSame(EditorialGates::normaliseUrl($base), EditorialGates::normaliseUrl($variant), $variant);
        }
        $this->assertNotSame(EditorialGates::normaliseUrl($base), EditorialGates::normaliseUrl($base.'?page=2'));
        $this->assertNotSame(EditorialGates::normaliseUrl($base), EditorialGates::normaliseUrl($base.'?outputType=json'));
    }

    public function test_neutrality_checklist_is_required_for_politics(): void
    {
        $politics = Category::firstOrCreate(['slug' => 'politics'], ['name' => 'Politics', 'description' => 'Politics.']);
        Category::firstOrCreate(['slug' => 'elections'], ['name' => 'Elections', 'description' => 'Elections.', 'parent_id' => $politics->id]);
        $this->assertTrue($this->gates->needsNeutrality(['section' => 'politics']));
        $this->assertTrue($this->gates->needsNeutrality(['section' => 'elections']));
        $this->assertFalse($this->gates->needsNeutrality(['section' => 'business']));
    }

    public function test_opinion_is_a_labelled_editorial_with_the_neutrality_checklist(): void
    {
        $all = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];
        $reasons = fn (array $p) => implode(' | ', $this->gates->g7Metadata($this->validPackage($p))->reasons);
        $editorial = ['kind' => 'opinion', 'headline' => 'Editorial: The CBN must explain its rate rise'];

        $this->assertSame('', $reasons($editorial + ['neutrality' => $all]));
        $this->assertStringContainsString('its headline must start with "Editorial:"', $reasons(['kind' => 'opinion', 'neutrality' => $all]));
        $this->assertStringContainsString('not confirmed: claims_attributed, sides_represented, no_loaded_language, facts_separate_from_analysis', $reasons($editorial));
        $this->assertStringContainsString('not confirmed: sides_represented', $reasons($editorial + ['neutrality' => ['sides_represented' => false] + $all]));
        foreach (['fact-check', 'live', 'sponsored', 'podcast'] as $kind) {
            $this->assertStringContainsString('kind must be one of: news, analysis, explainer, opinion', $reasons(['kind' => $kind, 'neutrality' => $all]), $kind);
        }
        $this->assertTrue($this->gates->needsNeutrality(['kind' => 'opinion', 'section' => 'business']));
    }

    public function test_politics_needs_the_whole_neutrality_checklist_at_submission(): void
    {
        Category::firstOrCreate(['slug' => 'politics'], ['name' => 'Politics', 'description' => 'Politics.']);
        Category::firstOrCreate(['slug' => 'accountability'], ['name' => 'Accountability', 'description' => 'Accountability.']);
        $all = ['claims_attributed' => true, 'sides_represented' => true, 'no_loaded_language' => true, 'facts_separate_from_analysis' => true];
        foreach (['politics', 'accountability'] as $section) {
            $this->assertFalse($this->gates->g7Metadata($this->validPackage(['section' => $section]))->pass);
            $this->assertFalse($this->gates->g7Metadata($this->validPackage(['section' => $section, 'neutrality' => ['no_loaded_language' => false] + $all]))->pass);
            $this->assertTrue($this->gates->g7Metadata($this->validPackage(['section' => $section, 'neutrality' => $all]))->pass, $section);
        }
        $this->assertTrue($this->gates->g7Metadata($this->validPackage(['section' => 'business']))->pass);
    }

    public function test_text_checks_ported_from_story_checks(): void
    {
        $this->assertNull(TextChecks::unsupportedFigure('Inflation was 24.2 percent.', 'Inflation eased to 24.2 per cent.'));
        $this->assertSame('$5', TextChecks::unsupportedFigure('It cost $5.', 'It cost N5.'));
        $this->assertNull(TextChecks::unsupportedFigure('On December 10 the bank met.', 'The bank met on 10 December.'));
        $this->assertSame(['we will act'], TextChecks::quotations('He said "we will act" today.'));
        $this->assertSame('a b c d e f g h i j k l', TextChecks::copiedRun(['x a b c d e f g h i j k l y'], ['a b c d e f g h i j k l'], 12));
        $this->assertNull(TextChecks::copiedRun(['He said "a b c d e f g h i j k l" today.'], ['a b c d e f g h i j k l'], 12));
    }

    private function media(array $attributes): Media
    {
        return Media::query()->create(array_merge([
            'uuid' => (string) Str::uuid(), 'status' => Media::APPROVED, 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'size' => 1000,
            'width' => 800, 'height' => 600, 'sha256' => hash('sha256', Str::random()), 'alt' => 'Central Bank building',
            'credit' => 'Photo: Someone, CC BY-SA 4.0, via Wikimedia Commons', 'license' => 'CC BY-SA 4.0',
            'scan_status' => 'clean', 'variants' => [], 'uploaded_by' => $this->desk->id,
        ], $attributes));
    }
}
