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
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\Fetch\FetchedResource;
use App\Services\Newsroom\Fetch\FetchException;
use App\Services\Newsroom\Fetch\SafeFetcher;
use App\Support\ArticleSlug;
use App\Support\TransferMirror;
use Illuminate\Support\Carbon;

/**
 * The server's editorial gates for automated-newsroom packages (docs/newsroom/ARCHITECTURE.md §4). The PC runs the
 * same checks first; the server's verdict is final. One method per gate, each returning a GateResult with reasons.
 * Package text is data: nothing in it is ever executed, followed or used to choose a rule.
 *
 * The payload has already passed the request's shape validation (PackageRules); these methods check its meaning.
 *
 * @phpstan-type Source array{id: string, url: string, outlet: string, title: string, published_at?: string|null, excerpt: string, type?: string|null, movement?: string|null, public_url?: string|null, english?: bool|null}
 * @phpstan-type Claim array{id: string, text: string, consequential: bool, source_ids: list<string>, attributed_to: string}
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
     * @return array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>, quality: array<string,mixed>}
     */
    public function submissionReport(array $payload, ?int $packageId = null, ?int $submittedBy = null): array
    {
        $evidence = [];
        $gates = [
            'G1' => $this->g1SourceAuthenticity($payload, ownerYes: TransferProof::ownerSaidYes($payload, $submittedBy, $packageId), evidence: $evidence),
            'G2' => $this->g2Dates($payload),
            'G3' => $this->g3Corroboration($payload, $submittedBy, $packageId),
            'G4' => $this->g4Traceability($payload),
            'G5' => $this->g5Rights($payload),
            'G7' => $this->g7Metadata($payload),
            'duplicate' => $this->duplicates($payload, $packageId),
        ] + $this->changeGate($payload);

        return EditorialQuality::assess($payload, $gates, $evidence);
    }

    /**
     * The gates re-run at publication (all but G1's network check, which ran at submission) plus G6.
     *
     * @return array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>, quality: array<string,mixed>}
     */
    public function publicationReport(NewsroomPackage $package, int $publishingTokenId): array
    {
        $payload = $package->payload;
        $recorded = $package->gate_report['submission']['gates']['G1']['grounding'] ?? null;
        $gates = [
            'G1' => $this->g1SourceAuthenticity($payload, false, is_array($recorded) ? array_map('strval', $recorded) : null,
                TransferProof::ownerSaidYes($payload, $package->newsroom_token_id, $package->id)),
            'G2' => $this->g2Dates($payload),
            'G3' => $this->g3Corroboration($payload, $package->newsroom_token_id, $package->id),
            'G4' => $this->g4Traceability($payload),
            'G5' => $this->g5Rights($payload),
            'G6' => $this->g6Verification($package, $publishingTokenId),
            'G7' => $this->g7Metadata($payload),
            'duplicate' => $this->duplicates($payload, $package->id),
        ] + $this->changeGate($payload);

        // The verification covers the submitted payload's hash. Recheck copy and overlap under
        // the publication lock, keeping the evidence findings from the actual source fetch.
        return EditorialQuality::assess($payload, $gates, [], $package->gate_report['submission']['quality'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function leastWords(array $p): int
    {
        $least = (int) config('newsroom_api.gates.body_words.min');
        $short = (int) config('newsroom_api.gates.change_body_words');

        return match ($p['change']['type'] ?? null) {
            'correction' => $short,
            'update' => min($least, max($short, (int) ceil(0.8 * Article::countWords((string) Article::query()->find((int) $p['change']['story'])?->body)))),
            default => $least,
        };
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, GateResult>
     */
    private function changeGate(array $p): array
    {
        return isset($p['change']) ? ['change' => $this->change($p)] : [];
    }

    /**
     * A package that updates or corrects a live story: the story is this desk's own, on the site, recent, in the same
     * section, not edited by a person and still at the revision the caller read; the text really changes; and the note
     * readers get is plain text that states and quotes nothing that is not in the sources or in the story as it stands.
     * Each reason starts with a short code, so the caller can tell a moved story from a bad text.
     *
     * @param  array<string, mixed>  $p
     */
    public function change(array $p): GateResult
    {
        $change = (array) $p['change'];
        $article = Article::query()->find((int) $change['story']);
        if ($article === null) {
            return GateResult::from(['not_found: story #'.(int) $change['story'].' does not exist']);
        }
        if (! $article->ai_generated || (int) $article->user_id !== (int) $this->account->find()?->id) {
            return GateResult::from(['not_ours: the automated newsroom may change only its own stories']);
        }
        $reasons = [];
        if (config('newsroom.independent_approval') || DeskSections::needsHumanReview($p)) {
            $reasons[] = 'needs_person: an editor approves every text now, so a live story is changed by a person';
        }
        if ($article->status !== ArticleStatus::Published || ! $article->isVisible()) {
            $reasons[] = 'not_live: the story is not on the site';
        } elseif ($article->publish_at?->lt(now()->subHours((int) config('newsroom_api.change_max_age_hours')))) {
            $reasons[] = 'too_old: the story was published more than '.config('newsroom_api.change_max_age_hours').' hours ago';
        }
        if ($article->corrections()->where('type', 'retraction')->exists()) {
            $reasons[] = 'retracted: the story was retracted';
        }
        if ($article->editedByStaff() || $article->correctedByStaff()) {
            $reasons[] = 'staff_edited: a person on our staff has edited this story or written a note on it';
        }
        if ((int) $article->revision !== (int) $change['revision']) {
            $reasons[] = 'revision_changed: the story is at revision '.$article->revision.', not '.(int) $change['revision'];
        }
        if ($article->category->slug !== ($p['section'] ?? null) || $article->kind->value !== ($p['kind'] ?? null)) {
            $reasons[] = 'section: a change keeps the section and the kind of the story';
        }
        if ($article->football_format !== null && ! isset($p['format'])) {
            $reasons[] = 'format: this is a football story ("'.$article->football_format.'"), so the change says again what it is: send "format", and "transfer_status" and "deal" where they still hold; what is left out is taken off the story';
        }
        if (filled($p['slug'] ?? null)) {
            $reasons[] = 'slug: a change keeps the address of the story';
        }
        if (trim((string) ($p['headline'] ?? '')) === $article->title && trim((string) ($p['summary'] ?? '')) === $article->excerpt && trim((string) ($p['body'] ?? '')) === trim((string) $article->body)
            && NewsroomPublisher::footballFields($p) === array_intersect_key($article->only(TransferMirror::FIELDS), NewsroomPublisher::footballFields($p))) {
            $reasons[] = 'nothing_changed: the text is the one already on the site';
        }

        $sources = $article->sourceRecords()->get();
        if (! $this->sameStory($article, $p, $sources->pluck('url')->filter()->all())) {
            $reasons[] = 'other_story: the text shares neither a source nor its main words with the story it changes';
        }
        $before = NewsroomPackage::query()->where('article_id', $article->id)->latest('id')->first();
        if ($before !== null && (($before->payload['movement'] ?? null) === true) !== (($p['movement'] ?? null) === true)) {
            $reasons[] = 'section: a change neither makes a story a movement story nor ends that';  // those have their own daily limit
        }

        $note = (string) $change['note'];
        $known = [$article->title, (string) $article->excerpt, TextChecks::renderedText($this->renderer->render((string) $article->body)),
            ...array_map(self::figureExcerpt(...), array_values($this->sourcesById($p))),
            // The names of the outlets the story had and has ("Two News 24").
            ...$sources->flatMap(fn (ArticleSource $s) => [(string) $s->publisher, (string) $s->outlet])->all(),
            ...array_map(fn (array $s) => (string) $s['outlet'], $this->sources($p))];
        if (($problem = TextChecks::plainTextProblem($note)) !== null) {
            $reasons[] = 'the note is shown as plain text, but '.$problem;
        }
        if (($figure = TextChecks::unsupportedFigure($note, $known)) !== null) {
            $reasons[] = 'the note states a figure that is in no source and not in the story: "'.mb_substr($figure, 0, 80).'"';
        }
        foreach (TextChecks::quotations($note) as $quotation) {
            $words = ' '.TextChecks::normalised($quotation).' ';
            if (array_filter($known, fn (string $text) => str_contains(' '.TextChecks::normalised($text).' ', $words)) === []) {
                $reasons[] = 'the note quotes words that are in no source and not in the story: "'.mb_substr($quotation, 0, 80).'"';
            }
        }
        array_push($reasons, ...self::copyReasons(['note' => $note], $this->sourcesById($p)));
        if (($domain = MovementChecks::namedAddress($note, DeskSections::movementDomainsOf($p))) !== null) {
            $reasons[] = 'the note names the address of a movement\'s own website ('.$domain.'); movement websites are never named or linked to readers';
        }
        $reader = ReaderText::forSources($sources);
        if (($named = $reader->named($note)) !== null) {
            $reasons[] = 'the note names '.$reader->label($named).', which readers are never shown';
        }
        if (DeskSections::isMovementStory($p) && ($terms = MovementChecks::loadedTerms($note)) !== []) {
            $reasons[] = 'the note uses loaded or celebratory words in the desk\'s own voice ('.implode(', ', $terms).')';
        }

        return GateResult::from($reasons);
    }

    /**
     * A change tells the same story: it shares a source with it, or its headline and summary share the main words.
     *
     * @param  array<string, mixed>  $p
     * @param  array<int, string>  $urls  the sources of the live story
     */
    private function sameStory(Article $article, array $p, array $urls): bool
    {
        if (array_intersect(array_map(self::normaliseUrl(...), $urls), array_map(fn (array $s) => self::normaliseUrl((string) $s['url']), $this->sources($p))) !== []) {
            return true;
        }
        $words = fn (string $text) => array_unique(array_filter(explode(' ', TextChecks::normalised($text)), fn (string $word) => mb_strlen($word) >= 5));

        return count(array_intersect($words($article->title.' '.$article->excerpt), $words(($p['headline'] ?? '').' '.($p['summary'] ?? '')))) >= 3;
    }

    /** How a reason ends when the story it names is the other engine's: both may write about the same news at the same time. */
    private const OTHER_ENGINE = ' and belongs to the other engine';

    /**
     * Whether a package was refused for nobody's fault: the live story it changes has moved on, the other engine was first,
     * or ($football: it came with a key of the football engine) the owner has not said yes. That does not count toward the
     * automatic pause.
     *
     * @param  array{gates: array<string, array{pass: bool, reasons: list<string>}>}  $report
     */
    public static function nobodysFault(array $report, bool $football): bool
    {
        return self::onlyFor($report, fn (string $gate, string $why) => match ($gate) {
            'change' => preg_match('/^(?:not_found|needs_person|not_live|too_old|retracted|staff_edited|revision_changed):/', $why) === 1,
            'duplicate' => str_ends_with($why, self::OTHER_ENGINE),
            'quality' => true, // Isolate a bad story without stopping the engine.
            default => $football && self::yesLifts($gate, $why),
        });
    }

    /**
     * Whether the owner's yes to exactly this text would lift every reason of a refused report.
     *
     * @param  array{gates: array<string, array{pass: bool, reasons: list<string>}>}  $report
     */
    public static function waitsForOwner(array $report): bool
    {
        return self::onlyFor($report, self::yesLifts(...));
    }

    private static function yesLifts(string $gate, string $why): bool
    {
        return match ($gate) {
            'G1' => preg_match('/^source \S+: '.self::NOT_PLAIN.'\b/', $why) === 1,
            'G3' => str_ends_with($why, TransferProof::YES),
            default => false,
        };
    }

    /**
     * Whether the report failed, and for reasons of this kind alone.
     *
     * @param  array{gates: array<string, array{pass: bool, reasons: list<string>}>}  $report
     * @param  callable(string, string): bool  $kind
     */
    private static function onlyFor(array $report, callable $kind): bool
    {
        $failed = array_filter($report['gates'], fn (array $gate) => ! $gate['pass']);
        foreach ($failed as $name => $gate) {
            if ($gate['reasons'] === [] || array_filter($gate['reasons'], fn (string $why) => ! $kind($name, $why)) !== []) {
                return false;
            }
        }

        return $failed !== [];
    }

    /** The media types G1 reads for grounding (a page whose text can be checked). */
    private const GROUNDING_TYPES = [...SafeFetcher::HTML_TYPES, 'text/plain', ...SafeFetcher::FEED_TYPES];

    /**
     * G1 source authenticity: every source address is https, on a public host name (no IP literal, no private or
     * reserved name), not on the blocklist; at least `min_sources` distinct registrable domains; and (when switched
     * on) each page is fetched through SafeFetcher (which also refuses hosts that resolve to private addresses) and the
     * source's excerpt must appear in the page's visible text as a contiguous run of words (grounding; feeds are read
     * by TextChecks::feedText); the source's title must appear on the page the same way (its text, <title> or og:title,
     * TextChecks::pageLabels) and its outlet on the page or in its address (outletNamed()), because both are shown to
     * readers as the outlet's own words (title_not_found, outlet_not_found; "found" means all three were found). A
     * source whose address redirects to another registrable domain, or to an address that fails the rules above, fails
     * with redirected_elsewhere. Fetching is sequential and bounded:
     * `reachability_max_bytes` per page, `fetch_timeout_seconds` per source (every redirect hop and DNS lookup
     * included) and `fetch_deadline_seconds` for the whole package; a source not reached in time fails with
     * deadline_exceeded. A host with no website of its own (archive, cache, translation proxy: `copy_hosts`) is refused.
     *
     * At publication ($checkReachability false) nothing is fetched: the grounding recorded at submission is required
     * instead ($recordedGrounding, source id => found ...), and shown again in the report.
     *
     * Movements desk (owner decision of 2026-12-12): a source of type `movement_statement` (a movement's own publication,
     * naming the movement in `movement`) is accepted only in a movement story while the movements desk is on; it may be
     * on a movement website (config autonomist_movements.movement_domains), which every other source and package is
     * refused, and it is fetched and grounded like any other source, so the statement is shown to be genuine.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, string>|null  $recordedGrounding
     */
    public function g1SourceAuthenticity(array $p, bool $checkReachability = true, ?array $recordedGrounding = null, bool $ownerYes = false, ?array &$evidence = null): GateResult
    {
        $reasons = [];
        $domains = [];
        $ids = [];
        $movementOpen = DeskSections::isMovementStory($p) && DeskSections::movementsOpen();
        $statementAllowed = [];
        // Review round 1, finding 1: the website of a statement on a movement's own site is the movement's too.
        $statementDomains = $movementOpen ? array_diff(DeskSections::movementDomainsOf($p), array_map('strtolower', array_map('strval', (array) config('autonomist_movements.movement_domains', [])))) : [];
        foreach ($this->sources($p) as $source) {
            $id = $source['id'];
            if (isset($ids[$id])) {
                $reasons[] = 'source id "'.$id.'" is used twice';
            }
            $ids[$id] = true;
            $statement = DeskSections::isMovementStatement($source);
            if ($statement && ! $movementOpen) {
                $reasons[] = 'source '.$id.': a movement\'s own statement may be a source only in a movement story while the movements desk is on';

                continue;
            }
            if ($statement && trim((string) ($source['movement'] ?? '')) === '') {
                $reasons[] = 'source '.$id.' is a movement\'s statement but names no movement (give "movement": "<the movement\'s name>")';
            } elseif ($statement && DeskSections::isStateBody((string) $source['movement'])) {
                // MV-10 (owner, 2026-12-12): any movement's statement is accepted, listed in config or not; only a state
                // body (army, police, a government) is refused, since its statement is an ordinary source.
                $reasons[] = 'source '.$id.' is marked as a movement\'s statement, but "'.mb_substr((string) $source['movement'], 0, 80)
                    .'" is a state body, not a movement (a government\'s, army\'s or police statement is an ordinary source: cite it without "type": "movement_statement")';
            }
            if (! $statement && DeskSections::outletNamesMovement($source)) {
                // Round 2, finding 1: a website whose own name names a movement is the movement's, whatever the type.
                $reasons[] = 'source '.$id.': its outlet "'.mb_substr($source['outlet'], 0, 80).'" names a movement, so the website is run by the movement: '
                    .'mark it "type": "movement_statement" with "movement" (in a movement story while the movements desk is on), or cite an independent website';

                continue;
            }
            if (! $statement && $statementDomains !== [] && DeskSections::isMovementSourceIn($source, $statementDomains)) {
                $reasons[] = 'source '.$id.' is on the same website as a movement\'s own statement in this package ('
                    .RegistrableDomain::ofUrl($source['url']).'), so it is run by the movement: mark it "type": "movement_statement" too, or cite an independent website';

                continue;
            }
            if (! $statement && trim((string) ($source['movement'] ?? '')) !== '') {
                $reasons[] = 'source '.$id.': only a source of type "movement_statement" names a movement';
            }
            $statementAllowed[$id] = $statement;
            $problem = $this->urlProblem($source['url'], $statement, $movementOpen);
            if ($problem !== null) {
                $reasons[] = 'source '.$id.': '.$problem;

                continue;
            }
            $domains[(string) RegistrableDomain::ofUrl($source['url'])] = true;
        }

        $min = (int) config('newsroom_api.gates.min_sources');
        // F0 (owner intent, "Report them, attributed"): a movement story may rest on one movement statement alone when it
        // says plainly that it could not be confirmed, attributes every claim from the statement and has an attributed
        // headline (singleStatementStory). Non-movement claims still need two websites (G3).
        // Owner, in chat 2026-12-13 ("Remove blockade restriction on my platform"): in the Igbo sections and movement
        // stories one website is enough when every consequential claim is credited by name, the headline credits it and
        // the body says it could not be confirmed (singleCreditedStory).
        if (count($domains) < $min && ! ($movementOpen && $this->singleStatementStory($p))
            && ! (count($domains) >= 1 && $this->singleCreditedStory($p))) {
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
                } elseif ($state !== 'found' && ! ($state === self::NOT_PLAIN && $ownerYes)) {
                    $reasons[] = 'source '.$source['id'].': '.$state.' at submission';
                }
            }

            return GateResult::from($reasons, $recordedGrounding ?? []);
        }
        if ($reasons !== []) {
            return GateResult::from($reasons);
        }

        $grounding = [];
        // Each address is fetched once, however many source entries cite it (several excerpts of one page): asking a
        // site for the same page again and again is what makes it answer 429 Too Many Requests.
        /** @var array<string, FetchedResource|FetchException> $pages */
        $pages = [];
        $deadline = now()->addSeconds((int) config('newsroom_api.gates.fetch_deadline_seconds'));
        foreach ($this->sources($p) as $source) {
            $id = $source['id'];
            $remaining = now()->diffInMilliseconds($deadline, false) / 1000;
            if ($remaining <= 0 && ! isset($pages[$source['url']])) {
                $grounding[$id] = 'deadline_exceeded';
                $reasons[] = 'source '.$id.': deadline_exceeded: the sources could not all be checked within '.config('newsroom_api.gates.fetch_deadline_seconds').' seconds';

                continue;
            }
            try {
                $page = $pages[$source['url']] ??= $this->fetchOrFailure($source['url'], min((float) config('newsroom_api.gates.fetch_timeout_seconds'), $remaining));
                if ($page instanceof FetchException) {
                    throw $page;
                }
            } catch (FetchException $e) {
                $grounding[$id] = 'unreachable';
                $reasons[] = 'source '.$id.' could not be reached: '.$e->getMessage();

                continue;
            }
            // The source is the website the address leads to: a redirect to another website (a shortener, an open
            // redirect, an archive copy) would ground the excerpt on a page the domain count and G3 never saw.
            $landed = RegistrableDomain::ofUrl($page->url);
            $landedProblem = $this->urlProblem($page->url, $statementAllowed[$id] ?? false, $movementOpen);
            if ($landed !== RegistrableDomain::ofUrl($source['url']) || $landedProblem !== null) {
                $grounding[$id] = 'redirected_elsewhere';
                $reasons[] = 'source '.$id.': redirected_elsewhere: the address leads to '.($landed ?? 'an address that is not a website')
                    .($landedProblem !== null ? ' ('.$landedProblem.')' : '').'; cite the page on its own website';

                continue;
            }
            $text = self::pageText($page);
            // The title and outlet are shown to readers in the story's source list as the outlet's own words: they must
            // be the page's (its text, <title> or og: names), not text the desk wrote (review R2-40).
            $named = $text."\n".(in_array($page->contentType, SafeFetcher::HTML_TYPES, true) ? TextChecks::pageLabels($page->body, $page->charset) : '');
            $failed = [];
            if (! TextChecks::containsWords($text, $source['excerpt'])) {
                $failed['excerpt_not_found'] = 'the excerpt does not appear, word for word, in the text of the page';
            } elseif (! TransferProof::standsPlainly($p, $source, in_array($page->contentType, SafeFetcher::HTML_TYPES, true) ? TextChecks::visibleBlocks($page->body, $page->charset) : $text)) {
                $failed[self::NOT_PLAIN] = 'the sentence that tells the end of the transfer is not a plain sentence of the page: it is a part of another sentence, a question or in a quotation there; without another proof the owner must say yes to this text first';
            }
            if (! TextChecks::containsWords($named, $source['title'])) {
                $failed['title_not_found'] = 'the title does not appear, word for word, on the page (its headline, <title> or og:title); copy the page\'s own headline';
            }
            if (! $this->outletNamed($source['outlet'], $named, $source['url'])) {
                $failed['outlet_not_found'] = 'the outlet name appears neither on the page nor in its address; name the outlet as its own page does';
            }
            $grounding[$id] = $failed === [] ? 'found' : (string) array_key_first($failed);
            if ($evidence !== null && $failed === [] && ($source['english'] ?? true) && ! DeskSections::isMovementStatement($source)) {
                // Bounded, request-local visible text. Never store source pages in a report or fetch them twice.
                $evidence[$id] = mb_substr($text, 0, 18000);
            }
            if ($ownerYes) {
                unset($failed[self::NOT_PLAIN]); // the story does not rest on this sentence; the state stays recorded for the publication
            }
            foreach ($failed as $state => $why) {
                $reasons[] = 'source '.$id.': '.$state.': '.$why;
            }
        }
        if ($reasons === []) {
            $grounding += $this->publicCopyGrounding($p, $pages, $deadline);
        }

        return GateResult::from($reasons, $grounding);
    }

    /**
     * The optional public copies of a package's movement statements (PackageRules `sources.*.public_url`, owner
     * 2026-12-13), checked like a source but never a reason to refuse the story. Grounding key "public_url:<source id>":
     * found (the copy is on another, acceptable website and carries the statement's excerpt word for word), refused: <why>
     * (PublicCopy::problem), unreachable, redirected_elsewhere, excerpt_not_found or deadline_exceeded. Only a copy found
     * here is shown to readers (NewsroomPublisher). Checked after every source, with the time left of the package's
     * deadline, so a copy never costs a source its own check.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, FetchedResource|FetchException>  $pages  pages already fetched for G1, by address
     * @return array<string, string>
     */
    private function publicCopyGrounding(array $p, array &$pages, Carbon $deadline): array
    {
        $out = [];
        $movementDomains = DeskSections::movementDomainsOf($p);
        foreach ($this->sources($p) as $source) {
            $copy = $source['public_url'] ?? null;
            if (! is_string($copy) || $copy === '' || ! DeskSections::isMovementStatement($source)) {
                continue;
            }
            $key = 'public_url:'.$source['id'];
            if (($problem = PublicCopy::problem($copy, $source['url'], $movementDomains)) !== null) {
                $out[$key] = 'refused: '.$problem;

                continue;
            }
            // Never the page of another statement of the package, which readers see unlinked (follow-up review of PR 62, P2).
            foreach ($this->sources($p) as $other) {
                if ($other['id'] !== $source['id'] && DeskSections::isMovementStatement($other) && $other['url'] !== ''
                    && ReaderText::pageOfUrl($copy, ReaderText::pageSetOf([$other['url']])) !== null) {
                    $out[$key] = 'refused: it is the address of another source of this story that readers see unlinked';

                    continue 2;
                }
            }
            $remaining = now()->diffInMilliseconds($deadline, false) / 1000;
            if ($remaining <= 0 && ! isset($pages[$copy])) {
                $out[$key] = 'deadline_exceeded';

                continue;
            }
            $page = $pages[$copy] ??= $this->fetchOrFailure($copy, min((float) config('newsroom_api.gates.fetch_timeout_seconds'), max($remaining, 0.001)));
            if ($page instanceof FetchException) {
                $out[$key] = 'unreachable';

                continue;
            }
            if (RegistrableDomain::ofUrl($page->url) !== RegistrableDomain::ofUrl($copy) || PublicCopy::problem($page->url, $source['url'], $movementDomains) !== null) {
                $out[$key] = 'redirected_elsewhere';

                continue;
            }
            $out[$key] = TextChecks::containsWords(self::pageText($page), $source['excerpt']) ? 'found' : 'excerpt_not_found';
        }

        return $out;
    }

    /** The state of a source whose sentence about the end of a transfer is not plain on its page (TransferProof::standsPlainly). */
    private const NOT_PLAIN = 'not_plain_on_page';

    /** The text of a fetched page that G1 reads: plain text as it is, a feed's items, an HTML page's visible text. */
    private static function pageText(FetchedResource $page): string
    {
        return match (true) {
            $page->contentType === 'text/plain' => $page->body,
            in_array($page->contentType, SafeFetcher::FEED_TYPES, true) => TextChecks::feedText($page->body, $page->charset),
            default => TextChecks::visibleText($page->body, $page->charset),
        };
    }

    /** A page for G1, or the failure to fetch it (kept, so the same address is not asked for again). */
    private function fetchOrFailure(string $url, float $timeout): FetchedResource|FetchException
    {
        try {
            return $this->fetcher->get($url, (int) config('newsroom_api.gates.reachability_max_bytes'), null, self::GROUNDING_TYPES, $timeout);
        } catch (FetchException $e) {
            return $e;
        }
    }

    /**
     * Whether a story in a single_source section, or a movement story (DeskSections::isSingleSourceStory), may rest on one
     * website (owner, 2026-12-13): the body carries the "could not independently confirm" line, every consequential claim
     * is credited by name (attributed_to; G3 checks each one) and the headline credits one of those names.
     *
     * @param  array<string, mixed>  $p
     */
    private function singleCreditedStory(array $p): bool
    {
        if (! DeskSections::isSingleSourceStory($p)) {
            return false;
        }
        $texts = $this->readerTexts($p);
        if (! MovementChecks::hasDisclosure($texts['body'])) {
            return false;
        }
        $names = [];
        foreach ($this->claims($p) as $claim) {
            if ($claim['attributed_to'] !== '') {
                $names[] = $claim['attributed_to'];
            } elseif ($claim['consequential']) {
                return false;
            }
        }

        return $names !== [] && MovementChecks::headlineAttributes($texts['headline'], $names);
    }

    /**
     * Whether a credited name is a named party (a group, official, outlet or organisation: "IPOB", "Imo Trumpeta",
     * "Amnesty International", "Nigerian Army", "تحالف السودان التأسيسي"), not a general label ("residents", "sources",
     * "the committee", "Police", "مصادر محلية", "les habitants"): it has a word that is not one of the general words and
     * starts with a capital letter, a digit or, in a script without capital letters (Arabic, Ethiopic, Hebrew, Chinese
     * ...), any letter (review of 2026-12-13; movements desk fix of 2026-12-13: Arabic, Amharic and Tigrinya names have no
     * capitals and were always refused). A word is compared in lower case without a French elided article ("l'armée") or
     * the Arabic article ("الشرطة").
     */
    private static function isNamedParty(string $name): bool
    {
        foreach (preg_split('/[^\p{L}\p{M}\p{N}\'’-]+/u', TextChecks::clean($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (preg_match('/^[\p{Lu}\p{Lt}\p{Lo}\p{N}]/u', $word) === 1 && ! in_array(self::genericForm($word), self::GENERIC_NAMES, true)) {
                return true;
            }
        }

        return false;
    }

    /** A word as it is compared with GENERIC_NAMES: lower case, without "l'"/"d'" or the Arabic article "ال" (also "وال", "بال", "لل"). */
    private static function genericForm(string $word): string
    {
        $word = mb_strtolower(str_replace('’', "'", $word));
        $word = (string) preg_replace("/^(?:l|d|qu)'(?=\p{L})/u", '', $word);
        $stripped = (string) preg_replace('/^(?:وال|بال|فال|كال|لل|ال)/u', '', $word);

        return mb_strlen($stripped) >= 2 ? $stripped : $word;
    }

    /**
     * General words that never name a party on their own (isNamedParty()), in English, French and Arabic (Arabic words
     * without the article, genericForm()).
     */
    private const GENERIC_NAMES = ['the', 'a', 'an', 'residents', 'resident', 'sources', 'source', 'witnesses', 'witness',
        'eyewitnesses', 'eyewitness', 'officials', 'official', 'police', 'army', 'military', 'troops', 'soldiers',
        'government', 'authorities', 'locals', 'villagers', 'youths', 'community', 'communities', 'committee', 'group',
        'groups', 'spokesman', 'spokesperson', 'spokeswoman', 'people', 'report', 'reports', 'media', 'observers',
        'activists', 'family', 'families', 'members', 'leaders', 'elders', 'security', 'agencies', 'agency', 'forces',
        'some', 'many', 'several', 'others', 'unnamed', 'anonymous', 'insiders', 'local', 'state',
        // French.
        'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'et', 'habitants', 'habitant', 'témoins', 'témoin', 'responsables',
        'responsable', 'autorités', 'gouvernement', 'armée', 'militaires', 'soldats', 'sécurité', 'sécuritaires',
        'locaux', 'locales', 'locale', 'villageois', 'jeunes', 'communauté', 'communautés', 'comité', 'groupe', 'groupes',
        'porte-parole', 'gens', 'rapport', 'rapports', 'médias', 'observateurs', 'militants', 'activistes', 'famille',
        'proches', 'membres', 'dirigeants', 'anciens', 'agence', 'agences', 'certains', 'plusieurs', 'autres', 'anonyme',
        'anonymes', 'informées', 'bien', 'état', 'officiels', 'officiel', 'policiers', 'gendarmerie', 'gendarmes',
        // Arabic.
        'مصادر', 'مصدر', 'سكان', 'ساكن', 'أهالي', 'اهالي', 'مواطنون', 'مواطنين', 'شهود', 'شاهد', 'عيان', 'مسؤولون', 'مسؤولين',
        'مسؤول', 'مسئولون', 'مسئول', 'شرطة', 'جيش', 'قوات', 'جنود', 'عسكريون', 'عسكري', 'عسكرية', 'أمن', 'أمني', 'أمنية',
        'حكومة', 'حكومي', 'حكومية', 'سلطات', 'سلطة', 'محلي', 'محلية', 'محليون', 'ناشطون', 'ناشطين', 'نشطاء', 'لجنة', 'مجموعة',
        'جماعة', 'متحدث', 'ناطق', 'تقارير', 'تقرير', 'إعلام', 'وسائل', 'مراقبون', 'عائلة', 'عائلات', 'أسر', 'أعضاء', 'قادة',
        'شيوخ', 'وكالة', 'وكالات', 'بعض', 'عدة', 'آخرون', 'مجهول', 'مجهولة', 'مطلع', 'مطلعة', 'مطلعون', 'مقربة', 'مقربون',
        'دولة', 'شباب', 'مجتمع', 'قرويون', 'منطقة', 'من', 'في', 'على', 'عن', 'و'];

    /**
     * F0: whether a movement story may rest on movement statements alone: it has a movement statement, the body carries
     * the "could not independently confirm" line, every claim that cites a statement is attributed to a movement, and
     * the headline attributes the claim to a movement whose statement it carries.
     *
     * @param  array<string, mixed>  $p
     */
    private function singleStatementStory(array $p): bool
    {
        $statements = array_values(array_filter($this->sources($p), fn (array $s) => DeskSections::isMovementStatement($s)));
        if ($statements === []) {
            return false;
        }
        $texts = $this->readerTexts($p);
        if (! MovementChecks::hasDisclosure($texts['body'])) {
            return false;
        }
        $statementIds = array_flip(array_map(fn (array $s) => $s['id'], $statements));
        foreach ($this->claims($p) as $claim) {
            if ($claim['attributed_to'] === '' && array_intersect_key($statementIds, array_flip($claim['source_ids'])) !== []) {
                return false;
            }
        }

        return MovementChecks::headlineAttributes($texts['headline'], array_map(fn (array $s) => (string) ($s['movement'] ?? ''), $statements));
    }

    /**
     * Whether a source's outlet name is the website's own: it appears, word for word, on the page (text, <title>, og:
     * names), or it is the name in the address ("Premium Times" for premiumtimesng.com, "The Punch" for punchng.com,
     * "Arise News" for arise.tv: the letters of the name inside the first label of the registrable domain, or that label
     * of 4 or more letters (or "punch" for "punchng": the label without such words at its end) followed only by words
     * outlets add to their name, OUTLET_SUFFIXES: "Arise TV Nigeria", "Punch Newspapers"). A free word after the name ("Arise Liar", "PunchNG Liars") is not the outlet's name (review R2-40).
     */
    private function outletNamed(string $outlet, string $named, string $url): bool
    {
        if (TextChecks::containsWords($named, $outlet)) {
            return true;
        }
        $letters = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(TextChecks::clean($outlet)));
        $letters = (string) preg_replace('/^the(?=[\p{L}\p{N}]{3})/u', '', $letters);
        $label = mb_strtolower(explode('.', (string) RegistrableDomain::ofUrl($url))[0]);
        if (mb_strlen($letters) < 3 || $label === '') {
            return false;
        }
        if (str_contains($label, $letters)) {
            return true;
        }
        // The name in the address, with or without the words it ends with ("punchng" is "punch" + "ng").
        foreach (array_unique([$label, (string) preg_replace('/(?:'.self::OUTLET_SUFFIXES.')+$/u', '', $label)]) as $name) {
            if (mb_strlen($name) >= 4 && str_starts_with($letters, $name)
                && preg_match('/^(?:'.self::OUTLET_SUFFIXES.')+$/u', mb_substr($letters, mb_strlen($name))) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a website is the named party's own (attributed claims, security review 2026-12-13): the name's letters
     * (without a leading "the") are exactly the first label of the registrable domain, either of them with the words
     * outlets add at the end (OUTLET_SUFFIXES) removed, at least 4 letters: "Imo Trumpeta" for imotrumpeta.com, "Premium
     * Times" for premiumtimesng.com. A name that is only part of the address ("Imo" for imotrumpeta.com) is not.
     */
    private function isOwnWebsite(string $name, string $url): bool
    {
        $letters = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(TextChecks::clean($name)));
        $letters = (string) preg_replace('/^the(?=[\p{L}\p{N}]{4})/u', '', $letters);
        $label = mb_strtolower(explode('.', (string) RegistrableDomain::ofUrl($url))[0]);
        $strip = fn (string $s): string => (string) preg_replace('/(?:'.self::OUTLET_SUFFIXES.')+$/u', '', $s);
        foreach ([$letters, $strip($letters)] as $a) {
            foreach ([$label, $strip($label)] as $b) {
                if (mb_strlen($a) >= 4 && $a === $b) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Words an outlet or organisation adds after the name in its address (outletNamed(), isOwnWebsite()), as letters
     * without spaces. "group", "international", "foundation" and "institute" (movements desk fix of 2026-12-13): "MENA
     * Rights Group" is menarights.org and "Amnesty International" amnesty.org.
     */
    private const OUTLET_SUFFIXES = 'news|newspapers?|tv|television|radio|online|live|media|ng|ngr|nigeria|africa|daily|com|group|international|foundation|institute';

    /**
     * G2 dates: the event date is not in the future (5 minutes' clock tolerance) and, for kind "news", no older than
     * `news_max_age_hours` (other kinds: `analysis_max_age_days`). No source is dated in the future. A news story also
     * needs at least one source whose published_at is within `news_max_age_hours` of now. Every date is ISO 8601 (see
     * date(): YYYY-MM-DD is midnight UTC; a date and time needs Z or an offset); any other form is "not a date".
     *
     * @param  array<string, mixed>  $p
     */
    public function g2Dates(array $p): GateResult
    {
        $reasons = [];
        $event = $this->date($p['event_date'] ?? null);
        if ($event === null) {
            $reasons[] = 'event_date is missing or not a date (YYYY-MM-DD, or an ISO 8601 date and time with Z or an offset)';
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
                    $reasons[] = 'source '.$source['id'].': published_at is not a date (YYYY-MM-DD, or an ISO 8601 date and time with Z or an offset)';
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
     * health) cites sources from at least two different registrable domains. A transfer told as completed or collapsed
     * needs the official word (TransferProof), for which the submitting key and the package's own number may matter.
     *
     * @param  array<string, mixed>  $p
     */
    public function g3Corroboration(array $p, ?int $submittedBy = null, ?int $packageId = null): GateResult
    {
        $byId = $this->sourcesById($p);
        $reasons = [];
        // Global coverage: in some sections (Autonomist Movements) every claim needs two independent websites.
        $everyClaim = DeskSections::allClaimsCorroborated($p);
        $movementStory = DeskSections::isMovementStory($p);
        $singleSource = DeskSections::isSingleSourceStory($p);
        $movementDomains = DeskSections::movementDomainsOf($p);
        foreach ($this->claims($p) as $claim) {
            // Movements desk (owner decision of 2026-12-12, "Report them, attributed"): a claim attributed to a movement
            // rests on that movement's own statement and says in its own text that it is the movement's claim.
            if ($claim['attributed_to'] !== '') {
                array_push($reasons, ...$this->attributedClaimProblems($claim, $byId, $singleSource));

                continue;
            }
            if (! $claim['consequential'] && ! $everyClaim) {
                continue;
            }
            $domains = [];
            $movementCited = false;
            foreach ($claim['source_ids'] as $sourceId) {
                if (! isset($byId[$sourceId])) {
                    continue;
                }
                // A website run by a movement is never an independent confirmation.
                if (DeskSections::isMovementSourceIn($byId[$sourceId], $movementDomains)) {
                    $movementCited = true;

                    continue;
                }
                $domains[(string) RegistrableDomain::ofUrl($byId[$sourceId]['url'])] = true;
            }
            unset($domains['']);
            if (count($domains) < 2) {
                $reasons[] = $movementCited
                    ? 'claim '.$claim['id'].' is backed by '.count($domains).' independent website(s) that are not run by a movement; two are needed, or, if it is the movement\'s own claim, mark it "attributed_to" the movement and write it as its claim'
                    : 'claim '.$claim['id'].' is '.($claim['consequential'] ? 'consequential' : 'in a section where every claim needs corroboration').' but is backed by '.count($domains).' independent website(s); two are needed';
            }
        }
        // Global coverage: in a movement story every quotation (declared, or quoted in the headline, summary or body)
        // must appear in the excerpts of two different websites, so a movement's words never rest on one source.
        if (DeskSections::isMovementStory($p)) {
            $quotations = [];
            foreach ((array) ($p['quotes'] ?? []) as $quote) {
                $quotations[] = (string) ($quote['text'] ?? '');
            }
            foreach ($this->readerTexts($p) as $text) {
                array_push($quotations, ...TextChecks::quotations($text));
            }
            array_push($quotations, ...TextChecks::blockQuotes($this->readerBody((string) ($p['body'] ?? ''))['html']));
            $seen = [];
            $speakers = [];
            foreach ((array) ($p['quotes'] ?? []) as $quote) {
                $speakers[TextChecks::normalised((string) ($quote['text'] ?? ''))][] = (string) ($quote['speaker'] ?? '');
            }
            foreach ($quotations as $quotation) {
                $normalised = TextChecks::normalised($quotation);
                if ($normalised === '' || isset($seen[$normalised])) {
                    continue;
                }
                $seen[$normalised] = true;
                // A movement's own words, found in its own statement (fetched and grounded by G1), rest on that statement,
                // but only when the story says they are the movement's (review round 1, finding 6): the declared speaker
                // is that movement (or names it: "IPOB spokesman ...") and every sentence quoting them attributes them to it.
                foreach ($byId as $source) {
                    if (DeskSections::isMovementStatement($source) && str_contains(' '.TextChecks::normalised($source['excerpt']).' ', ' '.$normalised.' ')
                        && $this->quotedAsMovement($normalised, (string) ($source['movement'] ?? ''), $speakers[$normalised] ?? [], $p)) {
                        continue 2;
                    }
                }
                $domains = [];
                foreach ($byId as $source) {
                    if (DeskSections::isMovementSourceIn($source, $movementDomains)) {
                        continue;
                    }
                    if (str_contains(' '.TextChecks::normalised($source['excerpt']).' ', ' '.$normalised.' ')) {
                        $domains[(string) RegistrableDomain::ofUrl($source['url'])] = true;
                    }
                }
                unset($domains['']);
                // Owner, in chat 2026-12-13 ("Remove blockade restriction on my platform"): one website's excerpt is enough.
                if ($domains === []) {
                    $reasons[] = 'the quotation "'.mb_substr(trim($quotation), 0, 80).'" in a movement story appears in no excerpt of a website not run by a movement; put it in a source\'s excerpt (or, if they are a movement\'s own words from its statement, declare the movement as the speaker and attribute them to it)';
                }
            }
            array_push($reasons, ...$this->movementFramingProblems($p, $byId));
        } elseif ($singleSource) {
            array_push($reasons, ...$this->movementFramingProblems($p, $byId));
        }
        array_push($reasons, ...TransferProof::problems($p, $submittedBy, $packageId));

        return GateResult::from($reasons);
    }

    /**
     * Why a claim attributed to a movement is not acceptable (MV-3): only in a movement story; it cites a statement by
     * that movement (a movement_statement source naming the same movement); its own text says it is a claim.
     *
     * @param  Claim  $claim
     * @param  array<string, Source>  $byId
     * @return list<string>
     */
    private function attributedClaimProblems(array $claim, array $byId, bool $singleSource): array
    {
        $name = $claim['attributed_to'];
        if (! $singleSource) {
            return ['claim '.$claim['id'].' is attributed to "'.mb_substr($name, 0, 80).'"; attributed claims are allowed only in movement stories and in the sections '
                .implode(', ', (array) config('newsroom_api.sections.single_source', []))];
        }
        if (! self::isNamedParty($name)) {
            return ['claim '.$claim['id'].' is attributed to "'.mb_substr($name, 0, 80).'", which is not a named party: credit a named group, official, outlet or organisation ("Imo Trumpeta", "Amnesty International", "the Anambra State Police Command"), never a general label such as residents, sources or police'];
        }
        $reasons = [];
        // A movement's statement counts only for that movement; any other source the claim cites (an outlet's report, a
        // rights group's report, an official's statement) may carry a claim credited by name (owner, 2026-12-13).
        $cites = false;
        foreach ($claim['source_ids'] as $sourceId) {
            $source = $byId[$sourceId] ?? null;
            if ($source === null) {
                continue;
            }
            if (DeskSections::isMovementStatement($source)) {
                $cites = $cites || MovementChecks::sameMovement((string) ($source['movement'] ?? ''), $name);

                continue;
            }
            // Any other source counts only when it is the named party's own website (its outlet is that name and the
            // name is in the page's address, outletNamed(): "Imo Trumpeta" on imotrumpeta.com; the outlet field alone is
            // the reporter's word, security review 2026-12-13) or when its excerpt, grounded word for word on the page by
            // G1, names that party: a claim is never credited to a name its source does not carry.
            if ((MovementChecks::sameMovement($source['outlet'], $name) && $this->isOwnWebsite($name, $source['url']))
                || MovementChecks::namesMovement($source['excerpt'], $name)) {
                $cites = true;
            }
        }
        if (! $cites) {
            $reasons[] = 'claim '.$claim['id'].' is attributed to '.mb_substr($name, 0, 80).' but cites no statement by '.mb_substr($name, 0, 80)
                .' (a source of type "movement_statement" with "movement": "'.mb_substr($name, 0, 80).'") and no other source that is its own page or names it in its excerpt';
        }
        if (! MovementChecks::attributesTo($claim['text'], $name)) {
            $reasons[] = 'claim '.$claim['id'].' is attributed to '.mb_substr($name, 0, 80).', so its text must say so ("'.mb_substr($name, 0, 80).' said ...", claimed, alleged, according to ...)';
        }

        return $reasons;
    }

    /**
     * Finding 6: whether a quotation found in a movement's statement is presented as that movement's words: a declared
     * speaker that is the movement or names it, and every headline, summary or body sentence quoting it attributes it to
     * the movement.
     *
     * @param  list<string>  $speakers
     * @param  array<string, mixed>  $p
     */
    private function quotedAsMovement(string $normalised, string $movement, array $speakers, array $p): bool
    {
        // Round 2, finding 4: the movement itself, or its name with an allowed role ("IPOB spokesman ..."); never a critic.
        $declared = array_filter($speakers, fn (string $speaker) => MovementChecks::speakerIsMovement($speaker, $movement));
        if (trim($movement) === '' || $declared === []) {
            return false;
        }
        $referent = false;
        $quoting = fn (string $sentence): bool => str_contains(' '.TextChecks::normalised($sentence).' ', ' '.$normalised.' ');
        foreach ($this->readerTexts($p) as $field => $text) {
            if (MovementChecks::unattributedTo($text, $movement, $quoting, $referent, $field === 'headline') !== []) {
                return false;
            }
            $referent = $referent || MovementChecks::namesMovement($text, $movement);
        }

        return true;
    }

    /**
     * How a movement story frames movements' claims (MV-3, MV-4): every headline, summary or body sentence that carries a
     * claim attributed to a movement attributes it (MovementChecks::unattributedSentences); the story names that
     * movement; the headline of a story that carries a movement's claim (an attributed claim or a movement's statement
     * among the sources) attributes it; and when every source is run by a movement, or a movement's claim rests only on
     * movement sources, the body says plainly that The Naija Mirror could not independently confirm it.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, Source>  $byId
     * @return list<string>
     */
    private function movementFramingProblems(array $p, array $byId): array
    {
        $reasons = [];
        $texts = $this->readerTexts($p);
        $movementDomains = DeskSections::movementDomainsOf($p);
        $attributed = array_values(array_filter($this->claims($p), fn (array $c) => $c['attributed_to'] !== ''));
        $unconfirmed = [];
        foreach ($attributed as $claim) {
            $name = $claim['attributed_to'];
            $referent = false;
            foreach ($texts as $field => $text) {
                // Readers read the headline, then the summary, then the body: a movement named in an earlier one may be
                // referred back to ("the group said ...") at the start of the next.
                foreach (MovementChecks::unattributedSentences($claim['text'], $name, $text, $referent, $field === 'headline') as $sentence) {
                    $reasons[] = 'the '.$field.' states the claim '.$claim['id'].' of '.mb_substr($name, 0, 80).' without attributing it: "'.mb_substr($sentence, 0, 120)
                        .'"; write it as the movement\'s claim, naming it or referring back to it ("IPOB said ...", "the group claimed ...", according to ...)';
                }
                $referent = $referent || MovementChecks::namesMovement($text, $name);
            }
            if (! MovementChecks::namesMovement(implode("\n", $texts), $name)) {
                $reasons[] = 'the story never names '.mb_substr($name, 0, 80).', to whom claim '.$claim['id'].' is attributed';
            }
            $independent = array_filter($claim['source_ids'], fn (string $id) => isset($byId[$id]) && ! DeskSections::isMovementSourceIn($byId[$id], $movementDomains));
            $ownStatement = array_filter($claim['source_ids'], fn (string $id) => isset($byId[$id]) && DeskSections::isMovementStatement($byId[$id])
                && MovementChecks::sameMovement((string) ($byId[$id]['movement'] ?? ''), $name));
            $websites = array_unique(array_map(fn (string $id) => (string) RegistrableDomain::ofUrl($byId[$id]['url']), $independent));
            // Resting on the movement's statement alone, or (owner, 2026-12-13) on one outlet's report alone.
            if ($independent === [] || ($ownStatement === [] && count($websites) < 2)) {
                $unconfirmed[] = $claim['id'];
            }
        }
        $statements = array_filter($byId, fn (array $s) => DeskSections::isMovementStatement($s));
        $names = array_values(array_unique(array_merge(array_map(fn (array $c) => $c['attributed_to'], $attributed), array_map(fn (array $s) => (string) ($s['movement'] ?? ''), $statements))));
        if (($attributed !== [] || $statements !== []) && ! MovementChecks::headlineAttributes($texts['headline'], $names)) {
            $reasons[] = 'the headline of a movement story that carries a movement\'s claim must attribute it to the movement ("<movement> says ...", "<movement>: ...", claims, alleges, accuses ...); it must not state the claim as fact';
        }
        $allMovement = $byId !== [] && array_filter($byId, fn (array $s) => ! DeskSections::isMovementSourceIn($s, $movementDomains)) === [];
        if (($allMovement || $unconfirmed !== []) && ! MovementChecks::hasDisclosure($texts['body'])) {
            $reasons[] = ($allMovement ? 'every source is run by a movement' : 'claim '.implode(', ', $unconfirmed).' rests only on a movement\'s own statement or on one source')
                .': the body must say so plainly, for example "The Naija Mirror could not independently confirm the movement\'s account."';
        }

        return $reasons;
    }

    /**
     * G4 evidence-to-claim traceability: at least one claim; every claim cites at least one source id that exists in
     * the package; every excerpt has 1 to `excerpt_max_words` words; every figure and date in the headline, summary
     * and body appears in one excerpt with the same value and unit (TextChecks, ported from StoryChecks). The body is
     * read as readers see it (readerTexts()): link addresses and real reference definitions are not shown, so they are
     * not read; bare URLs, the closing "Sources:" link list and the fixed AI disclosure sentence are left out; texts
     * are compared after NFKC, invisible-character, hyphen and digit normalisation. The cover caption (recorded by
     * withCover()) is held to the same rule, except a year that dates the photo (TextChecks::withoutPhotoYears); the alt
     * text, which describes what the photo shows ("two men"), is not read for figures.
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
            $excerpts[] = self::figureExcerpt($source);
        }

        // The package's own dates (event_date and each source's published_at, both checked by G2) may be named in the
        // story ("reported on 11 December") though no excerpt states them. They are written as dates ("11 December
        // 2026"), so they back only date figures: "11 members" still needs an excerpt.
        $dated = $excerpts;
        foreach ([$p['event_date'] ?? null, ...array_map(fn (array $s) => $s['published_at'] ?? null, $byId)] as $value) {
            if (($date = $this->date($value)) !== null) {
                $dated[] = $date->format('j F Y');
                $dated[] = $date->copy()->utc()->format('j F Y');
            }
        }
        $figure = TextChecks::unsupportedFigure(implode("\n\n", $this->readerTexts($p)), $dated);
        if ($figure !== null) {
            $reasons[] = 'figure or quantity not found in any source excerpt: "'.mb_substr($figure, 0, 80).'"';
        }
        // The cover caption is shown under the photo: its figures are held to the same rule, except a year that dates
        // the photo ("File photo, 2019"). The alt text describes what the photo shows ("two men shake hands"), so it is
        // not read for figures; G5 and G7 read it.
        $caption = $this->coverTexts($p)['cover caption'] ?? null;
        if ($caption !== null && ($figure = TextChecks::unsupportedFigure(TextChecks::withoutPhotoYears($caption), $excerpts)) !== null) {
            $reasons[] = 'the cover caption states a figure or quantity not found in any source excerpt: "'.mb_substr($figure, 0, 80)
                .'" (a caption says who or what the photo shows, where, and the year it was taken)';
        }
        // The facts of a transfer are shown beside the story: their words and their figures stand in one excerpt. A claim is
        // the package's own word and proves nothing.
        $known = [...$excerpts, ...array_column($byId, 'excerpt')];
        foreach (TransferMirror::facts($p['deal'] ?? null) as $fact => $value) {
            $value = (string) $value;
            $told = array_filter($known, fn (string $text) => TextChecks::containsWords($text, $value)) !== [];
            if (! $told || TextChecks::unsupportedFigure($value, $dated) !== null) {
                $reasons[] = 'a fact of the deal stands in no source, '.$fact.': "'.mb_substr($value, 0, 80).'" (use the words of a source, or leave the fact out)';
            }
        }

        return GateResult::from($reasons);
    }

    /**
     * G5 copyright and image rights, on the texts as readers see them (readerTexts(), and the cover's caption and alt
     * text recorded by withCover(): coverTexts()): no run of `copy_run_words`
     * words shared with any excerpt (outside attributed quotations); every declared quote is under 15 words
     * (TextChecks::quoteWordCount: "don't" is one word), found in its source's excerpt as whole words and has a
     * speaker; every quoted span in the headline, summary or body (TextChecks::quotations: every double quote style,
     * single quotes around 3+ words; the copy check exempts exactly these spans) and every Markdown block quote is
     * under 15 words and part of a declared quote or found in a source's excerpt, where it counts as a quote of that
     * source; at most `max_quotes_per_source` quote per source; the image (if any) belongs to this desk, is not
     * rejected, carries an allowed licence, a credit and alt text, and still shows the alt text and caption recorded in
     * the package at submission (so the text readers get is the text the verification was bound to).
     *
     * @param  array<string, mixed>  $p
     */
    public function g5Rights(array $p): GateResult
    {
        $byId = $this->sourcesById($p);
        $texts = $this->readerTexts($p) + $this->coverTexts($p) + $this->dealTexts($p);

        $reasons = self::copyReasons($texts, $byId);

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
            if (TextChecks::quoteWordCount($text) > $maxWords) {
                $reasons[] = $label.' has '.TextChecks::quoteWordCount($text).' words; quotes must be under '.($maxWords + 1).' words';
            }
            if (trim((string) ($quote['speaker'] ?? '')) === '') {
                $reasons[] = $label.' names no speaker';
            }
            // Whole words: "willing to resign" is not in "unwilling to resign".
            if (TextChecks::normalised($text) === '' || ! str_contains(' '.TextChecks::normalised($byId[$sourceId]['excerpt']).' ', ' '.TextChecks::normalised($text).' ')) {
                $reasons[] = $label.' is not in the excerpt of source '.$sourceId;
            }
        }
        // Every quoted span in the headline, summary and body, and every block quote: under the word limit, and either
        // part of a declared quote or found in a source's excerpt (then it counts as one quote of that source, once
        // however often it appears).
        $inline = [];
        foreach ($texts as $field => $text) {
            $quoted = TextChecks::quotations($text);
            if ($field === 'body') {
                array_push($quoted, ...TextChecks::blockQuotes($this->readerBody((string) ($p['body'] ?? ''))['html']));
            }
            foreach ($quoted as $quotation) {
                $normalised = TextChecks::normalised($quotation);
                if ($normalised === '') {
                    continue;
                }
                if (TextChecks::quoteWordCount($quotation) > $maxWords) {
                    $reasons[] = 'the '.$field.' quotes '.TextChecks::quoteWordCount($quotation).' words; quotes must be under '.($maxWords + 1).' words';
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

        array_push($reasons, ...$this->imageReasons($p));

        return GateResult::from($reasons);
    }

    /**
     * G5's copy check, one reason per copied run (TextChecks::copiedRuns()), at most `copy_runs_listed` of them and then
     * one line with how many more there are: every reason starts as the single reason did before, "12 or more
     * consecutive words copied from a source: "<the words>"", and adds the source and the text the run is in, so one
     * revision round can fix every run at once. The gate fails exactly when it did when only the first run was named.
     *
     * @param  array<string, string>  $texts  label (headline, summary, body, cover caption, cover alt text) => text
     * @param  array<array-key, array{excerpt: string}>  $byId  sourcesById()
     * @return list<string>
     */
    private static function copyReasons(array $texts, array $byId): array
    {
        if ($texts === []) {
            return [];
        }
        $runWords = (int) config('newsroom_api.gates.copy_run_words');
        $runs = TextChecks::copiedRuns($texts, array_map(fn (array $s): string => $s['excerpt'], $byId), $runWords);
        $listed = max(1, (int) config('newsroom_api.gates.copy_runs_listed', 10));
        $reasons = array_map(function (array $run) use ($runWords): string {
            $words = mb_strlen($run['words']) > 160 ? mb_substr($run['words'], 0, 157).'...' : $run['words'];
            $times = match ($run['count']) {
                1 => '',
                2 => 'twice ',
                default => $run['count'].' times ',
            };

            return $runWords.' or more consecutive words copied from a source: "'.$words.'"'
                .' ('.(count($run['sources']) > 1 ? 'sources ' : 'source ').implode(' and ', $run['sources']).', '.$times.'in the '.$run['text'].')';
        }, array_slice($runs, 0, $listed));
        if (count($runs) > $listed) {
            $reasons[] = 'and '.(count($runs) - $listed).' more runs of '.$runWords.' or more consecutive words copied from the source excerpts (only the first '
                .$listed.' are listed): rebuild every sentence that reports an excerpt';
        }

        return $reasons;
    }

    /**
     * The gates that read a cover, for a cover added to a story that is already published (POST /stories/{id}/cover,
     * NewsroomCovers). $p is the story's package (or, for a story without one, its headline, summary, body, section and
     * kind with no source excerpts) with the new image as image_media_id and its text recorded by withCover(). Only the
     * cover is checked, as at submission and publication: G4, its caption states no figure or quantity that no source
     * excerpt gives (except the year the photo was taken); G5, its caption and alt text copy no run of `copy_run_words`
     * words from an excerpt, and the image rights (imageReasons()); G7, its caption and alt text are plain text, name no
     * movement website, and in a movement story use no loaded words in the desk's own voice. The story's own text passed
     * every gate when it was published and is not changed by a cover.
     *
     * @param  array<string, mixed>  $p
     * @return array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>, grounding?: array<string, string>}>}
     */
    public function coverReport(array $p): array
    {
        $cover = $this->coverTexts($p);
        $excerpts = array_map(self::figureExcerpt(...), array_values($this->sourcesById($p)));

        $g4 = [];
        if (isset($cover['cover caption']) && ($figure = TextChecks::unsupportedFigure(TextChecks::withoutPhotoYears($cover['cover caption']), $excerpts)) !== null) {
            $g4[] = 'the cover caption states a figure or quantity not found in any source excerpt: "'.mb_substr($figure, 0, 80)
                .'" (a caption says who or what the photo shows, where, and the year it was taken)';
        }

        $g5 = [];
        if (($p['image_media_id'] ?? null) === null || ! is_array($p['cover'] ?? null)) {
            $g5[] = 'there is no image';
        }
        array_push($g5, ...self::copyReasons($cover, $this->sourcesById($p)));
        array_push($g5, ...$this->imageReasons($p));

        $g7 = TransferProof::pictureProblems($p);
        foreach ($cover as $label => $text) {
            if (($problem = TextChecks::plainTextProblem($text)) !== null) {
                $g7[] = 'the '.$label.' is shown as plain text, but '.$problem;
            }
            if (($domain = MovementChecks::namedAddress($text, DeskSections::movementDomainsOf($p))) !== null) {
                $g7[] = 'the '.$label.' names the address of a movement\'s own website ('.$domain.'); movement websites are never named or linked to readers';
            }
            if (DeskSections::isMovementStory($p) && ($terms = MovementChecks::loadedTerms($text)) !== []) {
                $g7[] = 'the '.$label.' uses loaded or celebratory words in the desk\'s own voice ('.implode(', ', $terms).'): attribute them to whoever used them, or leave them out';
            }
        }

        return self::report(['G4' => GateResult::from($g4), 'G5' => GateResult::from($g5), 'G7' => GateResult::from($g7)]);
    }

    /**
     * G5's image part: the image (if any) belongs to this desk, is not rejected, carries an allowed licence, a credit and
     * alt text, and still shows the alt text and caption recorded in the package ("cover", withCover()).
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function imageReasons(array $p): array
    {
        $reasons = [];
        if (($p['image_media_id'] ?? null) !== null) {
            $media = Media::query()->find((int) $p['image_media_id']);
            $desk = $this->account->find();
            if ($media === null || $desk === null || (int) $media->uploaded_by !== (int) $desk->id) {
                $reasons[] = 'the image is not one this desk submitted through POST /media';
            } elseif ($media->status === Media::REJECTED) {
                $reasons[] = 'the image was rejected';
            } else {
                if (! LicencePolicy::accepts($media->license) && ! DrawnCovers::isOurs($media)
                    && ! (DrawnCovers::isGraphic($media) && ($p['section'] ?? null) === TransferMirror::SECTION)) {
                    $reasons[] = 'the image licence is not allowed: '.($media->license ?: 'unknown');
                }
                if (blank($media->credit)) {
                    $reasons[] = 'the image has no credit';
                }
                if (blank($media->alt)) {
                    $reasons[] = 'the image has no alt text';
                }
                // The caption and alt text readers get are the ones recorded in the package (and so in its content
                // hash, which the verification is bound to) when it was submitted (review R2-37).
                $recorded = is_array($p['cover'] ?? null) ? $p['cover'] : [];
                $shown = self::coverOf($media);
                if (! array_key_exists('alt', $recorded) || $recorded['alt'] !== $shown['alt'] || ($recorded['caption'] ?? null) !== $shown['caption']) {
                    $reasons[] = 'the image\'s alt text or caption is not the one recorded when the package was submitted; submit the package again';
                }
            }
        }

        return $reasons;
    }

    /**
     * The package with the cover's alt text and caption recorded in it as "cover" (removed when there is no image, or
     * no such image): run on every package when it arrives (POST /packages and /packages/check), before the gates and
     * the content hash. The caption and alt text are written by the desk through POST /media and shown to readers with
     * the photo, so they are part of what the gates (G4, G5, G7) read and what the verification is bound to; G5 refuses
     * the package later if the image's text no longer matches (review R2-37). Any "cover" the caller sent is replaced.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function withCover(array $payload): array
    {
        unset($payload['cover']);
        $media = ($payload['image_media_id'] ?? null) !== null ? Media::query()->find((int) $payload['image_media_id']) : null;
        if ($media !== null) {
            $payload['cover'] = self::coverOf($media);
        }

        return $payload;
    }

    /** @return array{alt: string, caption: string|null} the cover text an image shows readers */
    private static function coverOf(Media $media): array
    {
        return ['alt' => (string) $media->alt, 'caption' => filled($media->caption) ? (string) $media->caption : null];
    }

    /**
     * The cover's caption and alt text as recorded in the package, by label, for G4, G5 and G7.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, string>
     */
    private function coverTexts(array $p): array
    {
        $cover = is_array($p['cover'] ?? null) ? $p['cover'] : [];

        return array_filter(['cover caption' => (string) ($cover['caption'] ?? ''), 'cover alt text' => (string) ($cover['alt'] ?? '')],
            fn (string $text) => trim($text) !== '');
    }

    /**
     * The facts of a deal (Transfer Mirror) as readers see them beside the story, held to the checks of every other text.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, string>
     */
    private function dealTexts(array $p): array
    {
        $texts = [];
        foreach (TransferMirror::facts($p['deal'] ?? null) as $fact => $value) {
            $texts['fact of the deal "'.$fact.'"'] = (string) $value;
        }

        return $texts;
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
     * data addresses are named and refused. Each source's title and outlet and the cover's caption and alt text are
     * plain text (TextChecks::plainTextProblem: no markup, web addresses or Markdown links) and an outlet has at most
     * `outlet_max_words` words.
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
        // Global coverage: allowed sections, sections the owner has not switched on, no editorials (DeskSections).
        array_push($reasons, ...DeskSections::problems($p));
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
        $least = $this->leastWords($p);
        if ($words < $least || $words > $gates['body_words']['max']) {
            $reasons[] = 'the body has '.$words.' words; '.$least.' to '.$gates['body_words']['max'].' are required';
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
            // Movements desk (owner decision of 2026-12-12): a movement's statement, or any movement website, is never linked.
            if ($this->movementLink($href, $p)) {
                $reasons[] = 'the body links to a movement\'s own website or statement, which is never linked to readers: '.mb_substr($href, 0, 120);

                continue;
            }
            if (! $this->allowedLink($href, $p)) {
                $reasons[] = $href === ''
                    ? 'the body has a link without a usable address (unsafe addresses are emptied when the story is shown)'
                    : 'the body links to an address that is not one of the sources or this site: '.mb_substr($href, 0, 120);
            }
        }
        // Movements desk: readers are never sent to a movement website, not even by its address written as text: in the
        // raw and the rendered body, the headline, summary, cover texts and every source's title, outlet and movement
        // (review round 1, findings 2, 3, 9 and 14; subdomains, Markdown escapes and HTML entities included).
        $raw = ['headline' => (string) ($p['headline'] ?? ''), 'summary' => (string) ($p['summary'] ?? ''), 'body' => $body,
            'body as shown' => TextChecks::renderedText($this->renderer->render($body))] + $this->coverTexts($p) + $this->dealTexts($p);
        foreach ($this->sources($p) as $source) {
            $raw['source '.$source['id'].' title'] = $source['title'];
            $raw['source '.$source['id'].' outlet'] = $source['outlet'];
            $raw['source '.$source['id'].' movement'] = (string) ($source['movement'] ?? '');
        }
        foreach ($raw as $field => $text) {
            if (($domain = MovementChecks::namedAddress($text, DeskSections::movementDomainsOf($p))) !== null) {
                $reasons[] = 'the '.$field.' names the address of a movement\'s own website ('.$domain.'); movement websites are never named or linked to readers';
            }
        }
        // Movements desk (MV-4): no loaded, endorsing or celebratory words in the desk's own voice.
        if (DeskSections::isMovementStory($p)) {
            foreach ($this->readerTexts($p) + $this->coverTexts($p) + $this->dealTexts($p) as $field => $text) {
                if (($terms = MovementChecks::loadedTerms($text)) !== []) {
                    $reasons[] = 'the '.$field.' uses loaded or celebratory words in the desk\'s own voice ('.implode(', ', $terms).'): attribute them to whoever used them, or leave them out';
                }
            }
        }
        // Texts shown to readers as plain text: each source's title and outlet (the story's source list) and the cover's
        // caption and alt text (reviews R2-37, R2-40), and the movement a statement is by.
        $plain = $this->coverTexts($p) + $this->dealTexts($p);
        $maxOutletWords = (int) $gates['outlet_max_words'];
        foreach ($this->sources($p) as $source) {
            $plain['source '.$source['id'].' title'] = $source['title'];
            $plain['source '.$source['id'].' outlet'] = $source['outlet'];
            if (trim((string) ($source['movement'] ?? '')) !== '') {
                $plain['source '.$source['id'].' movement'] = (string) $source['movement'];
                if (TextChecks::wordCount((string) $source['movement']) > $maxOutletWords) {
                    $reasons[] = 'source '.$source['id'].': the movement name has '.TextChecks::wordCount((string) $source['movement']).' words; at most '.$maxOutletWords;
                }
            }
            if (TextChecks::wordCount($source['outlet']) > $maxOutletWords) {
                $reasons[] = 'source '.$source['id'].': the outlet name has '.TextChecks::wordCount($source['outlet']).' words; at most '.$maxOutletWords.' (the name of the website or body, nothing more)';
            }
        }
        foreach ($plain as $label => $text) {
            if (($problem = TextChecks::plainTextProblem($text)) !== null) {
                $reasons[] = 'the '.$label.' is shown as plain text, but '.$problem;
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
     * The story a package changes is not a duplicate of it.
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
        $theirs = fn (string $section) => NewsEngine::ofSection($section)->id === NewsEngine::ofSection((string) ($p['section'] ?? ''))->id ? '' : self::OTHER_ENGINE;

        $articles = Article::query()->with('category:id,slug')->whereIn('status', [ArticleStatus::Published->value, ArticleStatus::Scheduled->value])
            ->whereNotNull('publish_at')->where('publish_at', '>=', $since)
            ->when($p['change']['story'] ?? null, fn ($q, $story) => $q->whereKeyNot($story))->get(['id', 'title', 'slug', 'category_id']);
        $articleUrls = ArticleSource::query()->whereIn('article_id', $articles->pluck('id'))->whereNotNull('url')->get(['article_id', 'url'])
            ->groupBy('article_id');
        // A changed story still is the story of the sources it had before.
        $changed = NewsroomPackage::query()->whereNotNull('changes_article_id')->whereIn('article_id', $articles->pluck('id'))->pluck('article_id')->unique();
        $earlier = NewsroomPackage::query()->whereIn('article_id', $changed)->get(['article_id', 'payload'])->groupBy('article_id');
        foreach ($articles as $article) {
            $its = [...($articleUrls[$article->id] ?? collect())->map(fn ($s) => (string) $s->url)->all(),
                ...($earlier[$article->id] ?? collect())->flatMap(fn (NewsroomPackage $x) => array_column((array) ($x->payload['sources'] ?? []), 'url'))->all()];
            $shared = count(array_intersect($urls, array_map(self::normaliseUrl(...), $its)));
            if (self::similarTitles($headline, (string) $article->title) || $shared >= $needed) {
                $reasons[] = 'looks like a duplicate of story #'.$article->id.' ('.$article->slug.')'.$theirs($article->category->slug);
            }
        }

        $packages = NewsroomPackage::query()->where('created_at', '>=', $packagesSince)
            ->whereIn('status', [NewsroomPackage::SUBMITTED, NewsroomPackage::VERIFIED, NewsroomPackage::HELD, NewsroomPackage::REVIEW])
            ->when($packageId, fn ($q) => $q->where('id', '!=', $packageId))->get();
        foreach ($packages as $package) {
            $otherUrls = array_map(fn ($s) => self::normaliseUrl((string) ($s['url'] ?? '')), (array) ($package->payload['sources'] ?? []));
            $shared = count(array_intersect($urls, $otherUrls));
            if (self::similarTitles($headline, $package->headline()) || $shared >= $needed) {
                $reasons[] = 'looks like a duplicate of package #'.$package->id.', which is still open'.$theirs((string) ($package->payload['section'] ?? ''));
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
     * Whether a package needs the full neutrality checklist: every opinion piece, every movement story
     * (DeskSections::isMovementStory, whatever its section), and stories in a neutrality section (config
     * gates.neutrality_sections) or one of its sub-sections.
     *
     * @param  array<string, mixed>  $p
     */
    public function needsNeutrality(array $p): bool
    {
        if (($p['kind'] ?? null) === 'opinion' || DeskSections::isMovementStory($p)) {
            return true;
        }
        // Igbo desk: a story also listed on a neutrality page (`also_in` igbo-politics or igbo-courts) needs it too.
        if (array_intersect((array) ($p['also_in'] ?? []), (array) config('newsroom_api.gates.neutrality_sections')) !== []) {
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

    /**
     * Why an address is not acceptable as a source, or null. $movementStatement: the source is a movement's statement
     * in a movement story while the movements desk is on, so a movement website is accepted; $movementOpen: the package
     * is such a movement story (the refusal then says how to mark a statement).
     */
    public static function urlProblem(string $url, bool $movementStatement = false, bool $movementOpen = false): ?string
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
        // Global coverage: a website run by a separatist movement is never a source (never linked, never an independent
        // confirmation), in any package; config autonomist_movements.movement_domains.
        if (DeskSections::isMovementHost($host) && ! ($movementStatement && $movementOpen)) {
            return $movementOpen
                ? 'the website '.$domain.' is run by a separatist or autonomist movement: to cite its own statement, mark it "type": "movement_statement" and name the movement ("movement": "<name>"); it is then never linked and never counts as an independent website'
                : 'the website '.$domain.' is run by a separatist or autonomist movement; cite independent outlets or official sources that report what it said';
        }
        // An archive, cache or translation-proxy copy would count one outlet's page as a second, independent website.
        foreach ((array) config('newsroom_api.gates.copy_hosts') as $copy) {
            if (RegistrableDomain::hostMatches($host, (string) $copy)) {
                return 'the website '.$copy.' serves copies of other websites\' pages (archive, cache or translation); cite the original address';
            }
        }
        // Any other host that carries a page's address in its own (a reader proxy such as r.jina.ai/https://..., a
        // translation or "unpaywall" service: ?u=https%3A%2F%2F...) serves that page under its own name too. Decoded
        // up to three times, so a doubly encoded address is found as well.
        $carried = ($parts['path'] ?? '').'?'.($parts['query'] ?? '');
        for ($i = 0; $i < 3 && str_contains($carried, '%'); $i++) {
            $carried = rawurldecode($carried);
        }
        if (preg_match('~(?<![a-z])https?:/~i', $carried) === 1) {
            return 'the address carries another address, so it serves a copy of another page (reader, translation or archive service); cite the original address';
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
        $movementDomains = DeskSections::movementDomainsOf($p);
        foreach ($this->sources($p) as $source) {
            if (DeskSections::isMovementSourceIn($source, $movementDomains)) {
                continue;
            }
            if (self::normaliseUrl(rawurldecode($source['url'])) === $link) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a rendered link goes to a movement's own website (config autonomist_movements.movement_domains) or to a
     * source of the package that is a movement's statement or on such a website (movements desk: never linked).
     *
     * @param  array<string, mixed>  $p
     */
    private function movementLink(string $href, array $p): bool
    {
        if (DeskSections::isMovementSourceIn(['url' => $href], DeskSections::movementDomainsOf($p))) {
            return true;
        }
        $link = self::normaliseUrl(rawurldecode($href));
        foreach ($this->sources($p) as $source) {
            if (DeskSections::isMovementStatement($source) && self::normaliseUrl(rawurldecode($source['url'])) === $link) {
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

    /**
     * An ISO 8601 date or date-time, or null: a date alone ("2026-12-10") is midnight UTC; a date and time
     * ("2026-12-10T18:30:00+01:00", "2026-12-10 18:30Z", seconds and fractions optional) needs Z or an offset.
     * Anything else (relative words such as "yesterday" or "2 hours ago", which would be read again against the clock
     * at every run, "12/11/2026", which PHP reads month first, a date without a year, an impossible date) is refused.
     */
    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        $time = '(?:[T ]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.\d{1,6})?)?(Z|[+-](?:[01]\d|2[0-3])(?::?[0-5]\d)?))';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})'.$time.'?$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        try {
            return isset($m[4]) ? Carbon::parse($value) : Carbon::createFromFormat('!Y-m-d', $value, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The body as last rendered by readerBody(): [body, its HTML, its text as readers see it].
     *
     * @var array{0: string, 1: string, 2: string}|null
     */
    private ?array $readerBody = null;

    /**
     * The headline, summary and body as readers see them, for G4 and G5: the headline and summary are shown as plain
     * text; the body is shown as rendered Markdown, so it is read from the HTML of the site's own renderer
     * (ContentRenderer, which story pages use) without its closing lines (TextChecks::withoutClosingLines). Bare web
     * addresses are left out of all three.
     *
     * @param  array<string, mixed>  $p
     * @return array{headline: string, summary: string, body: string}
     */
    private function readerTexts(array $p): array
    {
        return [
            'headline' => TextChecks::withoutAddresses((string) ($p['headline'] ?? '')),
            'summary' => TextChecks::withoutAddresses((string) ($p['summary'] ?? '')),
            'body' => $this->readerBody((string) ($p['body'] ?? ''))['text'],
        ];
    }

    /**
     * The body's rendered HTML and its text as readers see it (one render per body: G4 and G5 both read it).
     *
     * @return array{html: string, text: string}
     */
    private function readerBody(string $body): array
    {
        if ($this->readerBody === null || $this->readerBody[0] !== $body) {
            $html = $this->renderer->render(TextChecks::withoutClosingLines($body));
            $this->readerBody = [$body, $html, TextChecks::withoutAddresses(TextChecks::renderedText($html))];
        }

        return ['html' => $this->readerBody[1], 'text' => $this->readerBody[2]];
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
     * The excerpt as the figure checks read it: with English numbers when the page is not in English. Quotations, copying
     * and grounding (G1, G5) keep the words of the page.
     *
     * @param  Source  $source
     */
    private static function figureExcerpt(array $source): string
    {
        return ($source['english'] ?? true) ? $source['excerpt'] : TextChecks::englishNumbers($source['excerpt']);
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
            'attributed_to' => trim((string) ($c['attributed_to'] ?? '')),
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
