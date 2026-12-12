<?php

namespace Tests\Feature\Newsroom;

use App\Models\Category;
use App\Models\NewsroomToken;
use App\Models\Setting;
use App\Models\User;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Services\Newsroom\NewsroomAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Shared set-up for the automated newsroom API tests.
 *
 * SIMULATION: every "web" answer (source reachability, the Wikimedia Commons API and file downloads) comes from
 * Http::fake, and every DNS answer from a fake resolver given to SafeFetcher. No test touches the internet; these tests
 * show the server's logic, not that real sites or the real Commons API behave as faked.
 */
trait NewsroomApiHelpers
{
    protected User $desk;

    protected string $researchSecret;

    protected string $verifySecret;

    protected string $publishSecret;

    protected NewsroomToken $researchToken;

    protected NewsroomToken $verifyToken;

    protected NewsroomToken $publishToken;

    /** @var array<string, list<string>> host => fake DNS answer (default: one public address) */
    protected array $dns = [];

    protected function setUpNewsroom(): void
    {
        config(['newsroom.independent_approval' => false, 'newsroom_api.gates.check_reachability' => true]);
        $this->app->instance(SafeFetcher::class, new SafeFetcher(fn (string $host) => $this->dns[$host] ?? ['93.184.216.34']));
        $this->desk = app(NewsroomAccount::class)->ensure();
        Category::firstOrCreate(['slug' => 'business'], ['name' => 'Business', 'description' => 'Business news.']);
        // Separation of duties: three tokens, one per role (config newsroom_api.token_roles), as `newsroom:token --role` makes them.
        [$this->researchToken, $this->researchSecret] = NewsroomToken::issue('research-pc', ['stories:submit', 'media:submit', 'stories:read'], 90);
        [$this->verifyToken, $this->verifySecret] = NewsroomToken::issue('verify-pc', ['stories:verify', 'stories:read'], 90);
        [$this->publishToken, $this->publishSecret] = NewsroomToken::issue('publish-pc', ['stories:publish', 'stories:correct', 'stories:unpublish', 'stories:cover', 'stories:read'], 90);
        Setting::put('newsroom.ai_enabled', true);
    }

    /**
     * SIMULATION: every source address answers 200 text/html unless a more specific fake is given first. The default
     * page carries the valid package's excerpts (G1 grounding finds each source's excerpt in its page).
     */
    protected function fakeWeb(array $specific = []): void
    {
        $page = $this->sourcePage(...array_column($this->validPackage()['sources'], 'excerpt'));
        // A new response per request: a fake response's body stream is consumed (and closed) by SafeFetcher.
        Http::fake($specific + ['*' => fn () => Http::response($page, 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);
    }

    /**
     * SIMULATION: a news page with these paragraphs (escaped), some page furniture, a script and a style. Like the excerpts
     * in fakeWeb(), the valid package's source titles are on it (G1 finds each source's title on its page): the first
     * in <title> and the second as the headline, and the outlets are named by the page or by its address.
     */
    protected function sourcePage(string ...$paragraphs): string
    {
        [$first, $second] = array_column($this->validPackage()['sources'], 'title');

        return '<!doctype html><html><head><title>'.e($first).' - Source page</title><style>p{color:red}</style><script>var a = 1;</script></head><body>'
            .'<nav>Home | Business | Politics</nav><article><h1>'.e($second).'</h1>'
            .implode('', array_map(fn (string $p) => '<p>'.e($p).'</p>', $paragraphs)).'</article><footer>All rights reserved.</footer></body></html>';
    }

    protected function api(string $method, string $path, array $data = [], ?string $secret = null, ?string $key = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($secret !== null) {
            $headers['Authorization'] = 'Bearer '.$secret;
        }
        if ($method === 'POST') {
            $headers['Idempotency-Key'] = $key ?? (string) Str::uuid();
        }

        return $this->json($method, '/api/newsroom/v1'.$path, $data, $headers);
    }

    /** A package that passes every server gate (G1-G5, G7, duplicates). */
    protected function validPackage(array $overrides = []): array
    {
        return array_replace([
            'headline' => 'Central Bank of Nigeria raises benchmark rate to 27.5 per cent',
            'summary' => 'The central bank lifted its main lending rate as official data showed headline inflation easing to 24.2 percent in November.',
            'body' => self::BODY,
            'section' => 'business',
            'kind' => 'news',
            'event_date' => now()->subHours(2)->toIso8601String(),
            'sources' => [
                [
                    'id' => 'S1',
                    'url' => 'https://www.premiumtimesng.com/business/cbn-raises-rate.html',
                    'outlet' => 'Premium Times',
                    'title' => 'CBN raises rate',
                    'published_at' => now()->subHours(3)->toIso8601String(),
                    'excerpt' => 'The Central Bank of Nigeria raised its benchmark interest rate to 27.5 per cent on Tuesday, the monetary policy committee said.',
                ],
                [
                    'id' => 'S2',
                    'url' => 'https://nbs.gov.ng/news/inflation-november',
                    'outlet' => 'National Bureau of Statistics',
                    'title' => 'CPI and inflation report November',
                    'published_at' => now()->subDay()->toIso8601String(),
                    'excerpt' => 'Headline inflation eased to 24.2 percent in November, the National Bureau of Statistics reported on Monday.',
                    'type' => 'official',
                ],
            ],
            'claims' => [
                ['id' => 'C1', 'text' => 'The CBN raised its benchmark rate to 27.5 per cent.', 'consequential' => true, 'source_ids' => ['S1', 'S2']],
                ['id' => 'C2', 'text' => 'Headline inflation eased to 24.2 percent in November.', 'consequential' => false, 'source_ids' => ['S2']],
            ],
            'quotes' => [],
            'image_media_id' => null,
        ], $overrides);
    }

    /**
     * The valid package's sources at other addresses (so it is not a duplicate of the first package).
     *
     * @return list<array<string, string>>
     */
    protected function otherSources(string $tag = 'a'): array
    {
        $sources = $this->validPackage()['sources'];
        $sources[0]['url'] = 'https://punchng.com/business/rates-story-'.$tag;
        $sources[0]['outlet'] = 'Punch';
        $sources[1]['url'] = 'https://nbs.gov.ng/news/cpi-another-'.$tag;

        return $sources;
    }

    /** Submit, verify (other token) and return the package id. */
    protected function verifiedPackage(array $overrides = []): int
    {
        $submitted = $this->api('POST', '/packages', $this->validPackage($overrides), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');
        $this->api('POST', '/packages/'.$id.'/verification', [
            'verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash'),
        ], $this->verifySecret)->assertOk();

        return $id;
    }

    protected const BODY = <<<'TEXT'
The Central Bank of Nigeria has lifted its main lending benchmark to 27.5 per cent, according to a statement from its monetary policy committee after a meeting in Abuja.

Officials at the bank said the decision was aimed at slowing price rises that have squeezed household budgets across the country this year. The committee did not say how long the higher rate would stay in place.

Separate figures from the National Bureau of Statistics show headline inflation slowed to 24.2 percent in November. The statistics office published the data on Monday as part of its regular consumer price report.

Economists who follow the bank said the move signalled that policymakers remain worried about the cost of food and transport. Businesses have complained that borrowing costs are already high, and some lenders are expected to adjust their own rates in the coming weeks.

The bank is expected to publish a full communique explaining the vote of committee members. The Naija Mirror will update this story when that document is released and when market reaction becomes clearer.
TEXT;
}
