<?php

namespace App\Services\Newsroom;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\Category;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Models\NewsroomVerification;
use App\Services\Content\ContentRenderer;
use App\Services\Newsroom\Fetch\FetchException;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Support\ArticleSlug;
use Illuminate\Support\Carbon;

/**
 * The server's editorial gates for automated-newsroom packages (docs/newsroom/ARCHITECTURE.md §4). The PC runs the
 * same checks first; the server's verdict is final. One method per gate, each returning a GateResult with reasons.
 * Package text is data: nothing in it is ever executed, followed or used to choose a rule.
 *
 * The payload has already passed the request's shape validation (PackageRules); these methods check its meaning.
 *
 * @phpstan-type Source array{id: string, url: string, outlet: string, title: string, published_at?: string|null, excerpt: string, type?: string|null}
 * @phpstan-type Claim array{id: string, text: string, consequential: bool, source_ids: list<string>}
 * @phpstan-type Quote array{text: string, source_id: string, speaker: string}
 */
class EditorialGates
{
    /** Host names (or endings) that are never public sources. */
    private const PRIVATE_HOST_ENDINGS = ['.local', '.localhost', '.internal', '.intranet', '.lan', '.home', '.corp', '.test', '.invalid', '.example', '.onion', '.arpa'];

    public function __construct(private readonly SafeFetcher $fetcher, private readonly NewsroomAccount $account, private readonly ContentRenderer $renderer) {}

    /**
     * Gates G1-G5 and G7 plus duplicate detection, run when a package arrives (G6 needs the verification; G8 is the
     * publication itself).
     *
     * @param  array<string, mixed>  $payload
     * @return array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>}
     */
    public function submissionReport(array $payload, ?int $packageId = null): array
    {
        $gates = [
            'G1' => $this->g1SourceAuthenticity($payload),
            'G2' => $this->g2Dates($payload),
            'G3' => $this->g3Corroboration($payload),
            'G4' => $this->g4Traceability($payload),
            'G5' => $this->g5Rights($payload),
            'G7' => $this->g7Metadata($payload),
            'duplicate' => $this->duplicates($payload, $packageId),
        ];

        return self::report($gates);
    }

    /**
     * The gates re-run at publication (all but G1's network check, which ran at submission) plus G6.
     *
     * @return array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>}
     */
    public function publicationReport(NewsroomPackage $package, int $publishingTokenId): array
    {
        $payload = $package->payload;
        $recorded = $package->gate_report['submission']['gates']['G1']['grounding'] ?? null;
        $gates = [
            'G1' => $this->g1SourceAuthenticity($payload, false, is_array($recorded) ? array_map('strval', $recorded) : null),
            'G2' => $this->g2Dates($payload),
            'G3' => $this->g3Corroboration($payload),
            'G4' => $this->g4Traceability($payload),
            'G5' => $this->g5Rights($payload),
            'G6' => $this->g6Verification($package, $publishingTokenId),
            'G7' => $this->g7Metadata($payload),
            'duplicate' => $this->duplicates($payload, $package->id),
        ];

        return self::report($gates);
    }

    /** The media types G1 reads for grounding (a page whose text can be checked). */
    private const GROUNDING_TYPES = [...SafeFetcher::HTML_TYPES, 'text/plain', ...SafeFetcher::FEED_TYPES];

    /**
     * G1 source authenticity: every source address is https, on a public host name (no IP literal, no private or
     * reserved name), not on the blocklist; at least `min_sources` distinct registrable domains; and (when switched
     * on) each page is fetched through SafeFetcher (which also refuses hosts that resolve to private addresses) and the
     * source's excerpt must appear in the page's visible text as a contiguous run of words (grounding). Fetching is
     * sequential and bounded: `reachability_max_bytes` per page, `fetch_timeout_seconds` per request and
     * `fetch_deadline_seconds` for the whole package; a source not reached in time fails with deadline_exceeded.
     *
     * At publication ($checkReachability false) nothing is fetched: the grounding recorded at submission is required
     * instead ($recordedGrounding, source id => found ...), and shown again in the report.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, string>|null  $recordedGrounding
     */
    public function g1SourceAuthenticity(array $p, bool $checkReachability = true, ?array $recordedGrounding = null): GateResult
    {
        $reasons = [];
        $domains = [];
        $ids = [];
        foreach ($this->sources($p) as $source) {
            $id = $source['id'];
            if (isset($ids[$id])) {
                $reasons[] = 'source id "'.$id.'" is used twice';
            }
            $ids[$id] = true;
            $problem = $this->urlProblem($source['url']);
            if ($problem !== null) {
                $reasons[] = 'source '.$id.': '.$problem;

                continue;
            }
            $domains[(string) RegistrableDomain::ofUrl($source['url'])] = true;
        }

        $min = (int) config('newsroom_api.gates.min_sources');
        if (count($domains) < $min) {
            $reasons[] = 'the sources come from '.count($domains).' distinct website(s); at least '.$min.' are needed';
        }

        if (! config('newsroom_api.gates.check_reachability')) {
            return GateResult::from($reasons);
        }
        if (! $checkReachability) {
            foreach ($this->sources($p) as $source) {
                $state = $recordedGrounding[$source['id']] ?? null;
                if ($state === null) {
                    $reasons[] = 'source '.$source['id'].': no grounding was recorded at submission; submit the package again';
                } elseif ($state !== 'found') {
                    $reasons[] = 'source '.$source['id'].': '.$state.' at submission';
                }
            }

            return GateResult::from($reasons, $recordedGrounding ?? []);
        }
        if ($reasons !== []) {
            return GateResult::from($reasons);
        }

        $grounding = [];
        $deadline = now()->addSeconds((int) config('newsroom_api.gates.fetch_deadline_seconds'));
        foreach ($this->sources($p) as $source) {
            $id = $source['id'];
            $remaining = now()->diffInMilliseconds($deadline, false) / 1000;
            if ($remaining <= 0) {
                $grounding[$id] = 'deadline_exceeded';
                $reasons[] = 'source '.$id.': deadline_exceeded: the sources could not all be checked within '.config('newsroom_api.gates.fetch_deadline_seconds').' seconds';

                continue;
            }
            try {
                $page = $this->fetcher->get($source['url'], (int) config('newsroom_api.gates.reachability_max_bytes'), null, self::GROUNDING_TYPES,
                    min((float) config('newsroom_api.gates.fetch_timeout_seconds'), $remaining));
            } catch (FetchException $e) {
                $grounding[$id] = 'unreachable';
                $reasons[] = 'source '.$id.' could not be reached: '.$e->getMessage();

                continue;
            }
            $text = $page->contentType === 'text/plain' ? $page->body : TextChecks::visibleText($page->body);
            if (TextChecks::containsWords($text, $source['excerpt'])) {
                $grounding[$id] = 'found';
            } else {
                $grounding[$id] = 'excerpt_not_found';
                $reasons[] = 'source '.$id.': excerpt_not_found: the excerpt does not appear, word for word, in the text of the page';
            }
        }

        return GateResult::from($reasons, $grounding);
    }

    /**
     * G2 dates: the event date is not in the future (5 minutes' clock tolerance) and, for kind "news", no older than
     * `news_max_age_hours` (other kinds: `analysis_max_age_days`). No source is dated in the future. A news story also
     * needs at least one source whose published_at is within `news_max_age_hours` of now.
     *
     * @param  array<string, mixed>  $p
     */
    public function g2Dates(array $p): GateResult
    {
        $reasons = [];
        $event = $this->date($p['event_date'] ?? null);
        if ($event === null) {
            $reasons[] = 'event_date is missing or not a date';
        } else {
            if ($event->gt(now()->addMinutes(5))) {
                $reasons[] = 'event_date is in the future';
            }
            if (($p['kind'] ?? null) === 'news') {
                $hours = (int) config('newsroom_api.gates.news_max_age_hours');
                if ($event->lt(now()->subHours($hours))) {
                    $reasons[] = 'the event is older than '.$hours.' hours: too old for a news story (send it as analysis or explainer)';
                }
            } elseif ($event->lt(now()->subDays((int) config('newsroom_api.gates.analysis_max_age_days')))) {
                $reasons[] = 'the event is older than '.config('newsroom_api.gates.analysis_max_age_days').' days';
            }
        }
        $hours = (int) config('newsroom_api.gates.news_max_age_hours');
        $fresh = 0;
        foreach ($this->sources($p) as $source) {
            if (! empty($source['published_at'])) {
                $published = $this->date($source['published_at']);
                if ($published === null) {
                    $reasons[] = 'source '.$source['id'].': published_at is not a date';
                } elseif ($published->gt(now()->addMinutes(5))) {
                    $reasons[] = 'source '.$source['id'].': published_at is in the future';
                } elseif ($published->gte(now()->subHours($hours))) {
                    $fresh++;
                }
            }
        }
        // A news story rests on current reporting: at least one source dated within the news window (undated sources
        // do not count).
        if (($p['kind'] ?? null) === 'news' && $fresh === 0) {
            $reasons[] = 'a news story needs at least one source published within the last '.$hours.' hours (sources without published_at do not count)';
        }

        return GateResult::from($reasons);
    }

    /**
     * G3 corroboration: every claim marked consequential (deaths, money, accusations, election results, court rulings,
     * health) cites sources from at least two different registrable domains.
     *
     * @param  array<string, mixed>  $p
     */
    public function g3Corroboration(array $p): GateResult
    {
        $byId = $this->sourcesById($p);
        $reasons = [];
        foreach ($this->claims($p) as $claim) {
            if (! $claim['consequential']) {
                continue;
            }
            $domains = [];
            foreach ($claim['source_ids'] as $sourceId) {
                if (isset($byId[$sourceId])) {
                    $domains[(string) RegistrableDomain::ofUrl($byId[$sourceId]['url'])] = true;
                }
            }
            unset($domains['']);
            if (count($domains) < 2) {
                $reasons[] = 'claim '.$claim['id'].' is consequential but is backed by '.count($domains).' independent website(s); two are needed';
            }
        }

        return GateResult::from($reasons);
    }

    /**
     * G4 evidence-to-claim traceability: at least one claim; every claim cites at least one source id that exists in
     * the package; every excerpt has 1 to `excerpt_max_words` words; every figure and date in the headline, summary
     * and body appears in some excerpt with the same value and unit (TextChecks, ported from StoryChecks). Link
     * addresses, bare URLs, the "Sources:" line and the AI disclosure line are left out; texts are compared after
     * NFKC, invisible-character and digit normalisation.
     *
     * @param  array<string, mixed>  $p
     */
    public function g4Traceability(array $p): GateResult
    {
        $byId = $this->sourcesById($p);
        $reasons = [];
        $claims = $this->claims($p);
        if ($claims === []) {
            $reasons[] = 'the package lists no claims';
        }
        $claimIds = [];
        foreach ($claims as $claim) {
            if (isset($claimIds[$claim['id']])) {
                $reasons[] = 'claim id "'.$claim['id'].'" is used twice';
            }
            $claimIds[$claim['id']] = true;
            if ($claim['source_ids'] === []) {
                $reasons[] = 'claim '.$claim['id'].' cites no source';
            }
            foreach ($claim['source_ids'] as $sourceId) {
                if (! isset($byId[$sourceId])) {
                    $reasons[] = 'claim '.$claim['id'].' cites source "'.$sourceId.'", which is not in the package';
                }
            }
        }

        $max = (int) config('newsroom_api.gates.excerpt_max_words');
        $excerpts = [];
        foreach ($byId as $source) {
            $words = TextChecks::wordCount($source['excerpt']);
            if ($words === 0) {
                $reasons[] = 'source '.$source['id'].' has an empty excerpt';
            } elseif ($words > $max) {
                $reasons[] = 'source '.$source['id'].' excerpt has '.$words.' words; at most '.$max.' are allowed';
            }
            $excerpts[] = $source['excerpt'];
        }

        $figure = TextChecks::unsupportedFigure(TextChecks::withoutAddresses($this->storyText($p)), implode("\n", $excerpts));
        if ($figure !== null) {
            $reasons[] = 'figure or quantity not found in any source excerpt: "'.mb_substr($figure, 0, 80).'"';
        }

        return GateResult::from($reasons);
    }

    /**
     * G5 copyright and image rights: no run of `copy_run_words` words shared with any excerpt (outside attributed
     * quotations); every declared quote is under 15 words, found in its source's excerpt and has a speaker; every quoted
     * span in the headline, summary or body (TextChecks::quotations: straight, curly, low-9 and guillemet double quotes,
     * single quotes around 3+ words) is under 15 words and part of a declared quote or found in a source's excerpt,
     * where it counts as a quote of that source; at most `max_quotes_per_source` quote per source; the image (if any)
     * belongs to this desk, is not rejected, carries an allowed licence, a credit and alt text.
     *
     * @param  array<string, mixed>  $p
     */
    public function g5Rights(array $p): GateResult
    {
        $byId = $this->sourcesById($p);
        $reasons = [];
        $excerpts = array_map(fn (array $s) => $s['excerpt'], array_values($byId));

        $run = TextChecks::copiedRun([(string) $p['headline'], (string) $p['summary'], (string) $p['body']], $excerpts, (int) config('newsroom_api.gates.copy_run_words'));
        if ($run !== null) {
            $reasons[] = config('newsroom_api.gates.copy_run_words').' or more consecutive words copied from a source: "'.mb_substr($run, 0, 160).'"';
        }

        $perSource = [];
        $declared = [];
        $maxWords = (int) config('newsroom_api.gates.quote_max_words');
        foreach ((array) ($p['quotes'] ?? []) as $index => $quote) {
            $label = 'quote '.($index + 1);
            $sourceId = (string) ($quote['source_id'] ?? '');
            $text = (string) ($quote['text'] ?? '');
            $perSource[$sourceId] = ($perSource[$sourceId] ?? 0) + 1;
            $declared[] = TextChecks::normalised($text);
            if (! isset($byId[$sourceId])) {
                $reasons[] = $label.' cites source "'.$sourceId.'", which is not in the package';

                continue;
            }
            if (TextChecks::wordCount($text) > $maxWords) {
                $reasons[] = $label.' has '.TextChecks::wordCount($text).' words; quotes must be under '.($maxWords + 1).' words';
            }
            if (trim((string) ($quote['speaker'] ?? '')) === '') {
                $reasons[] = $label.' names no speaker';
            }
            if (! str_contains(TextChecks::normalised($byId[$sourceId]['excerpt']), TextChecks::normalised($text))) {
                $reasons[] = $label.' is not in the excerpt of source '.$sourceId;
            }
        }
        // Every quoted span in the headline, summary and body: under the word limit, and either part of a declared quote
        // or found in a source's excerpt (then it counts as one quote of that source, once however often it appears).
        $inline = [];
        foreach (['headline', 'summary', 'body'] as $field) {
            foreach (TextChecks::quotations((string) $p[$field]) as $quotation) {
                $normalised = TextChecks::normalised($quotation);
                if ($normalised === '') {
                    continue;
                }
                if (TextChecks::wordCount($quotation) > $maxWords) {
                    $reasons[] = 'the '.$field.' quotes '.TextChecks::wordCount($quotation).' words; quotes must be under '.($maxWords + 1).' words';
                }
                if (array_filter($declared, fn (string $d) => $d !== '' && str_contains(' '.$d.' ', ' '.$normalised.' ')) !== []) {
                    continue;
                }
                $from = null;
                foreach ($byId as $sourceId => $source) {
                    if (str_contains(' '.TextChecks::normalised($source['excerpt']).' ', ' '.$normalised.' ')) {
                        $from = (string) $sourceId;
                        break;
                    }
                }
                if ($from === null) {
                    $reasons[] = 'the '.$field.' quotes words that are not a declared quote or in a source excerpt: "'.mb_substr($quotation, 0, 80).'"';
                } elseif (! isset($inline[$normalised])) {
                    $inline[$normalised] = true;
                    $perSource[$from] = ($perSource[$from] ?? 0) + 1;
                }
            }
        }
        $maxQuotes = (int) config('newsroom_api.gates.max_quotes_per_source');
        foreach ($perSource as $sourceId => $count) {
            if ($count > $maxQuotes) {
                $reasons[] = 'source '.$sourceId.' is quoted '.$count.' times; at most '.$maxQuotes.' quote per source';
            }
        }

        if (($p['image_media_id'] ?? null) !== null) {
            $media = Media::query()->find((int) $p['image_media_id']);
            $desk = $this->account->find();
            if ($media === null || $desk === null || (int) $media->uploaded_by !== (int) $desk->id) {
                $reasons[] = 'the image is not one this desk submitted through POST /media';
            } elseif ($media->status === Media::REJECTED) {
                $reasons[] = 'the image was rejected';
            } else {
                if (! LicencePolicy::accepts($media->license)) {
                    $reasons[] = 'the image licence is not allowed: '.($media->license ?: 'unknown');
                }
                if (blank($media->credit)) {
                    $reasons[] = 'the image has no credit';
                }
                if (blank($media->alt)) {
                    $reasons[] = 'the image has no alt text';
                }
            }
        }

        return GateResult::from($reasons);
    }

    /**
     * G6 accuracy and neutrality: a verification record that passed (verdict "pass", no unsupported statement), made by
     * a token other than the submitting one, bound to the package's current content hash; the publishing token is
     * neither the submitting nor the verifying token (three tokens per story); politics and accountability stories
     * carry the full neutrality checklist.
     */
    public function g6Verification(NewsroomPackage $package, int $publishingTokenId): GateResult
    {
        $reasons = [];
        /** @var NewsroomVerification|null $verification */
        $verification = $package->verifications()->first();
        if ($verification === null) {
            $reasons[] = 'no independent verification has been recorded';
        } else {
            if ((int) $verification->newsroom_token_id === (int) $package->newsroom_token_id) {
                $reasons[] = 'the verification came from the submitting token';
            }
            if ($publishingTokenId === (int) $verification->newsroom_token_id || $publishingTokenId === (int) $package->verified_by_token_id) {
                $reasons[] = 'the verifying token may not publish the package it verified';
            }
            if (! hash_equals($package->content_hash, $verification->content_hash) || ! hash_equals($package->content_hash, NewsroomPackage::hashPayload($package->payload))) {
                $reasons[] = 'the verification does not match the package content';
            }
            if (! $verification->passed || $verification->verdict !== 'pass' || $verification->unsupported_statements !== []) {
                $reasons[] = 'the verification did not pass';
            }
        }
        if ($publishingTokenId === (int) $package->newsroom_token_id) {
            $reasons[] = 'the submitting token may not publish its own package';
        }
        foreach ($this->unconfirmedNeutrality($package->payload) as $field) {
            $reasons[] = 'the neutrality checklist item "'.$field.'" is not confirmed (required for this section or kind)';
        }

        return GateResult::from($reasons);
    }

    /**
     * G7 SEO and metadata: headline and summary lengths, an existing section, an allowed kind (an opinion headline starts
     * "Editorial:"), the full neutrality checklist where needed (needsNeutrality), a free slug (current or
     * earlier addresses of any story), body length, and a body that embeds nothing (no images, charts or videos) and,
     * as rendered by the site's Markdown renderer, links only to the package's own sources or to this site; script and
     * data addresses are named and refused.
     *
     * @param  array<string, mixed>  $p
     */
    public function g7Metadata(array $p): GateResult
    {
        $reasons = [];
        $gates = (array) config('newsroom_api.gates');
        foreach (['headline' => 'headline', 'summary' => 'summary'] as $field => $label) {
            $length = mb_strlen(trim((string) ($p[$field] ?? '')));
            if ($length < $gates[$field]['min'] || $length > $gates[$field]['max']) {
                $reasons[] = 'the '.$label.' has '.$length.' characters; '.$gates[$field]['min'].' to '.$gates[$field]['max'].' are required';
            }
        }
        if (! Category::query()->where('slug', (string) ($p['section'] ?? ''))->exists()) {
            $reasons[] = 'section "'.mb_substr((string) ($p['section'] ?? ''), 0, 60).'" does not exist';
        }
        if (! in_array($p['kind'] ?? null, (array) config('newsroom_api.kinds'), true)) {
            $reasons[] = 'kind must be one of: '.implode(', ', (array) config('newsroom_api.kinds'));
        }
        $prefix = (string) config('newsroom_api.opinion_headline_prefix');
        if (($p['kind'] ?? null) === 'opinion' && ! str_starts_with(trim((string) ($p['headline'] ?? '')), $prefix)) {
            $reasons[] = 'an opinion piece is a house editorial: its headline must start with "'.$prefix.'"';
        }
        if (($missing = $this->unconfirmedNeutrality($p)) !== []) {
            $reasons[] = 'this section or kind needs the full neutrality checklist, every item true ('
                .implode(', ', (array) config('newsroom_api.gates.neutrality_checklist')).'); not confirmed: '.implode(', ', $missing);
        }
        if (filled($p['slug'] ?? null)) {
            $slug = ArticleSlug::normalise((string) $p['slug']);
            if ($slug === '' || $slug !== $p['slug'] || strlen($slug) > (int) $gates['slug_max']) {
                $reasons[] = 'the slug must be lower-case letters, numbers and dashes, at most '.$gates['slug_max'].' characters';
            } elseif (! ArticleSlug::isFree($slug)) {
                $reasons[] = 'the slug "'.$slug.'" is used (now or earlier) by another story';
            }
        }

        $body = (string) ($p['body'] ?? '');
        $words = Article::countWords($body);
        if ($words < $gates['body_words']['min'] || $words > $gates['body_words']['max']) {
            $reasons[] = 'the body has '.$words.' words; '.$gates['body_words']['min'].' to '.$gates['body_words']['max'].' are required';
        }
        if (preg_match('/!\[|\[(?:chart|video):\d+\]|\bmedia:\d+/i', $body) === 1) {
            $reasons[] = 'the body may not embed images, charts or videos (send the image as image_media_id)';
        }
        foreach ($this->links($body) as $link) {
            if (preg_match('/^\s*(?:javascript|data|vbscript)\s*:/i', $link) === 1) {
                $reasons[] = 'the body links to a script or data address, which is never allowed: '.mb_substr($link, 0, 120);
            }
        }
        foreach ($this->renderedLinks($body) as $href) {
            if (! $this->allowedLink($href, $p)) {
                $reasons[] = $href === ''
                    ? 'the body has a link without a usable address (unsafe addresses are emptied when the story is shown)'
                    : 'the body links to an address that is not one of the sources or this site: '.mb_substr($href, 0, 120);
            }
        }

        return GateResult::from($reasons);
    }

    /**
     * Duplicate detection: a similar headline (Jaccard similarity of words >= `title_similarity`) or two shared source
     * addresses (one when the package has a single source; addresses compared with normaliseUrl) with
     *  - a story that is published or scheduled, with its publication time in the last `duplicate_days` days (drafts,
     *    stories in review and archived stories do not count), or
     *  - another package still in the pipeline (submitted, verified, held or review) created in the last
     *    `duplicate_package_hours` hours (refused and published packages do not count).
     *
     * @param  array<string, mixed>  $p
     */
    public function duplicates(array $p, ?int $packageId = null): GateResult
    {
        $since = now()->subDays((int) config('newsroom_api.gates.duplicate_days'));
        $packagesSince = now()->subHours((int) config('newsroom_api.gates.duplicate_package_hours'));
        $headline = (string) ($p['headline'] ?? '');
        $urls = array_values(array_unique(array_map(fn (array $s) => self::normaliseUrl($s['url']), $this->sources($p))));
        $needed = min(2, max(1, count($urls)));
        $reasons = [];

        $articles = Article::query()->whereIn('status', [ArticleStatus::Published->value, ArticleStatus::Scheduled->value])
            ->whereNotNull('publish_at')->where('publish_at', '>=', $since)->get(['id', 'title', 'slug']);
        $articleUrls = ArticleSource::query()->whereIn('article_id', $articles->pluck('id'))->whereNotNull('url')->get(['article_id', 'url'])
            ->groupBy('article_id');
        foreach ($articles as $article) {
            $shared = count(array_intersect($urls, ($articleUrls[$article->id] ?? collect())->map(fn ($s) => self::normaliseUrl((string) $s->url))->all()));
            if (self::similarTitles($headline, (string) $article->title) || $shared >= $needed) {
                $reasons[] = 'looks like a duplicate of story #'.$article->id.' ('.$article->slug.')';
            }
        }

        $packages = NewsroomPackage::query()->where('created_at', '>=', $packagesSince)
            ->whereIn('status', [NewsroomPackage::SUBMITTED, NewsroomPackage::VERIFIED, NewsroomPackage::HELD, NewsroomPackage::REVIEW])
            ->when($packageId, fn ($q) => $q->where('id', '!=', $packageId))->get();
        foreach ($packages as $package) {
            $otherUrls = array_map(fn ($s) => self::normaliseUrl((string) ($s['url'] ?? '')), (array) ($package->payload['sources'] ?? []));
            $shared = count(array_intersect($urls, $otherUrls));
            if (self::similarTitles($headline, $package->headline()) || $shared >= $needed) {
                $reasons[] = 'looks like a duplicate of package #'.$package->id.', which is still open';
            }
        }

        return GateResult::from($reasons);
    }

    /**
     * The neutrality checklist items not confirmed (not exactly true) in a package that needs the checklist.
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function unconfirmedNeutrality(array $p): array
    {
        if (! $this->needsNeutrality($p)) {
            return [];
        }
        $given = is_array($p['neutrality'] ?? null) ? $p['neutrality'] : [];

        return array_values(array_filter((array) config('newsroom_api.gates.neutrality_checklist'), fn (string $field) => ($given[$field] ?? null) !== true));
    }

    /**
     * Whether a package needs the full neutrality checklist: every opinion piece, and stories in a neutrality section
     * (config gates.neutrality_sections) or one of its sub-sections.
     *
     * @param  array<string, mixed>  $p
     */
    public function needsNeutrality(array $p): bool
    {
        if (($p['kind'] ?? null) === 'opinion') {
            return true;
        }
        $category = Category::query()->where('slug', (string) ($p['section'] ?? ''))->first();
        if ($category === null) {
            return false;
        }
        $sections = (array) config('newsroom_api.gates.neutrality_sections');
        $parent = $category->parent_id ? Category::query()->whereKey($category->parent_id)->value('slug') : null;

        return in_array($category->slug, $sections, true) || in_array($parent, $sections, true);
    }

    /** Query parameters that only track a visit or pick a page format, dropped by normaliseUrl (utm_* as well). */
    private const TRACKING_PARAMETERS = ['fbclid', 'gclid', 'mc_cid', 'mc_eid', 'ref', 'ref_src', 'amp'];

    /**
     * An address in a comparable form: lower-case scheme and host, no "www.", no fragment, no trailing slash, no
     * tracking parameters (utm_*, fbclid, gclid, mc_cid, mc_eid, ref, ref_src, amp, and outputType=amp), the
     * remaining parameters sorted.
     */
    public static function normaliseUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || ! isset($parts['host'])) {
            return strtolower(trim($url));
        }
        $host = strtolower($parts['host']);
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $query = '';
        if (isset($parts['query'])) {
            parse_str($parts['query'], $params);
            $params = array_filter($params, fn ($value, $key) => ! str_starts_with(strtolower((string) $key), 'utm_')
                && ! in_array(strtolower((string) $key), self::TRACKING_PARAMETERS, true)
                && ! (strtolower((string) $key) === 'outputtype' && is_string($value) && strtolower($value) === 'amp'), ARRAY_FILTER_USE_BOTH);
            ksort($params);
            $query = $params === [] ? '' : '?'.http_build_query($params);
        }

        return strtolower($parts['scheme'] ?? 'https').'://'.$host.rtrim($parts['path'] ?? '', '/').$query;
    }

    public static function similarTitles(string $a, string $b): bool
    {
        $words = fn (string $t) => array_fill_keys(array_filter(explode(' ', TextChecks::normalised($t))), true);
        $wa = $words($a);
        $wb = $words($b);
        if ($wa === [] || $wb === []) {
            return false;
        }

        return count(array_intersect_key($wa, $wb)) / count($wa + $wb) >= (float) config('newsroom_api.gates.title_similarity');
    }

    /** Why an address is not acceptable as a source, or null. */
    private function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 || ! isset($parts['host'])) {
            return 'not a valid address';
        }
        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            return 'only https addresses are accepted';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'addresses with user information are refused';
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return 'only the standard https port is accepted';
        }
        $host = rtrim(strtolower($parts['host']), '.');
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || preg_match('/^[0-9.]+$|^0x/i', $host) === 1) {
            return 'IP addresses are not accepted as sources';
        }
        if (! str_contains($host, '.') || $host === 'localhost') {
            return 'private host names are not accepted';
        }
        foreach (self::PRIVATE_HOST_ENDINGS as $ending) {
            if (str_ends_with($host, $ending)) {
                return 'private host names are not accepted';
            }
        }
        $domain = RegistrableDomain::of($host);
        if ($domain === null) {
            return 'the host has no registrable domain';
        }
        foreach ((array) config('newsroom_api.gates.blocklist') as $blocked) {
            if (RegistrableDomain::hostMatches($host, (string) $blocked)) {
                return 'the website '.$blocked.' is on the blocklist';
            }
        }

        return null;
    }

    /**
     * The address of every link in the body as readers will get it: the body rendered by the site's own Markdown
     * renderer (ContentRenderer, the one story pages use), then every <a> read from the HTML. This sees what a pattern
     * over the Markdown can miss (entity-encoded schemes, reference links, autolinks, nested brackets).
     *
     * @return list<string>
     */
    private function renderedLinks(string $body): array
    {
        $html = $this->renderer->render($body);
        if (trim($html) === '') {
            return [];
        }
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $links = [];
        foreach ($document->getElementsByTagName('a') as $anchor) {
            $links[] = trim($anchor->getAttribute('href'));
        }

        return $links;
    }

    /**
     * A rendered link is allowed when it points to one of the package's sources (compared with normaliseUrl), to this
     * site (the host of config app.url, with or without "www.", over https) or is a path on this site ("/politics/...").
     * Anything else, empty addresses (what the renderer leaves of javascript:, data: and other unsafe addresses),
     * protocol-relative addresses and other schemes (mailto:, http:) is refused.
     *
     * @param  array<string, mixed>  $p
     */
    private function allowedLink(string $href, array $p): bool
    {
        if ($href === '' || str_starts_with($href, '//') || str_starts_with($href, '\\')) {
            return false;
        }
        if (str_starts_with($href, '/')) {
            return ! str_contains($href, '\\');
        }
        $parts = parse_url($href);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        $site = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $site = str_starts_with($site, 'www.') ? substr($site, 4) : $site;
        $host = strtolower($parts['host']);
        if ($site !== '' && ($host === $site || $host === 'www.'.$site)) {
            return true;
        }
        $link = self::normaliseUrl(rawurldecode($href));
        foreach ($this->sources($p) as $source) {
            if (self::normaliseUrl(rawurldecode($source['url'])) === $link) {
                return true;
            }
        }

        return false;
    }

    /**
     * Link addresses written in the Markdown (inline, reference definitions, autolinks), as written; used to name
     * script and data addresses, which the renderer would otherwise silently empty.
     *
     * @return list<string>
     */
    private function links(string $body): array
    {
        preg_match_all('/\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)|^\s{0,3}\[[^\]]+\]:\s*<?(\S+?)>?(?:\s|$)|<((?:https?|ftp|mailto|javascript|data):[^>\s]+)>/mi', $body, $matches);

        return array_values(array_filter(array_merge($matches[1], $matches[2], $matches[3]), fn ($link) => $link !== ''));
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $p */
    private function storyText(array $p): string
    {
        return (string) ($p['headline'] ?? '')."\n\n".(string) ($p['summary'] ?? '')."\n\n".(string) ($p['body'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<Source>
     */
    private function sources(array $p): array
    {
        return array_values((array) ($p['sources'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, Source>
     */
    private function sourcesById(array $p): array
    {
        $byId = [];
        foreach ($this->sources($p) as $source) {
            $byId[$source['id']] ??= $source;
        }

        return $byId;
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<Claim>
     */
    private function claims(array $p): array
    {
        return array_values(array_map(fn (array $c) => [
            'id' => (string) $c['id'], 'text' => (string) $c['text'], 'consequential' => (bool) ($c['consequential'] ?? false),
            'source_ids' => array_values(array_map('strval', (array) ($c['source_ids'] ?? []))),
        ], (array) ($p['claims'] ?? [])));
    }

    /**
     * @param  array<string, GateResult>  $gates
     * @return array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>}
     */
    private static function report(array $gates): array
    {
        $passed = true;
        $out = [];
        foreach ($gates as $name => $result) {
            $passed = $passed && $result->pass;
            $out[$name] = $result->toArray();
        }

        return ['passed' => $passed, 'gates' => $out];
    }
}
