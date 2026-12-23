<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleKind;
use App\Enums\FactCheckRating;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\Correction;
use App\Models\LiveUpdate;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\IndependentOutlets;
use App\Services\Newsroom\PublicCopy;
use App\Services\Newsroom\ReaderText;
use App\Services\Newsroom\TextChecks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Corrections timeline, source records, fact-check verdicts and live updates attached to an article. */
class ArticleExtrasController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ContentCache $cache,
        private readonly \App\Services\Editorial\ArticleWorkflow $workflow,
    ) {}

    /** Corrections are permanent and public; they cannot be edited or removed once posted. */
    public function storeCorrection(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('manageCorrections', $article);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Correction::TYPES))],
            'note' => ['required', 'string', 'max:3000'],
        ]);
        // A correction is published at once and is permanent: never a movement website's address, nor the address of a
        // source of the story readers see unlinked (round 8 of PR 62; the newsroom's correction route checks the same).
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        if (($named = $reader->named($data['note'])) !== null) {
            throw ValidationException::withMessages(['note' => 'This note is shown to readers, but it names '.$reader->label($named).'. Leave the address out.']);
        }

        // Under the story's row lock: the automated newsroom may be about to change this story (NewsroomPublisher::change).
        $correction = DB::transaction(function () use ($data, $article, $request) {
            Article::query()->whereKey($article->id)->lockForUpdate()->value('id');

            return Correction::create($data + ['article_id' => $article->id, 'user_id' => $request->user()->id, 'published_at' => now()]);
        });
        // A correction is a content change for readers and search engines (dateModified).
        Article::query()->whereKey($article->id)->update(['content_updated_at' => now()]);
        $this->audit->record('article.correction_added', $article, ['type' => $correction->type]);
        $this->cache->bump();

        return back()->with('message', Correction::TYPES[$data['type']].' published on the article.');
    }

    /** A refused source sends the editor back to the "Add a source" form, with what was typed (final review of 49161a7). */
    public function storeSource(Request $request, Article $article): RedirectResponse
    {
        try {
            return $this->addSource($request, $article);
        } catch (ValidationException $e) {
            throw $e->redirectTo(url()->previous().'#add-source');
        }
    }

    private function addSource(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('manageSources', $article);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'url' => ['nullable', 'url:https,http', 'max:2048'],
            'publisher' => ['nullable', 'string', 'max:160'],
            'source_type' => ['required', Rule::in(array_keys(ArticleSource::TYPES))],
            'accessed_on' => ['nullable', 'date', 'before_or_equal:today'],
            'published_on' => ['nullable', 'date', 'before_or_equal:today'],
            'outlet' => ['nullable', 'string', 'max:160'],
            'public_url' => ['nullable', 'string', 'max:2048'],
            'on_movement_site' => ['nullable', 'boolean'],
        ]);
        [$onMovementSite, $markBy] = self::movementSiteMark($data);
        unset($data['on_movement_site']);
        // A public copy is a link readers may follow beside a source shown unlinked (Services\Newsroom\PublicCopy): never a
        // movement's website, never the source's own website. Movement websites by the same rule the page uses
        // (ArticleSource::movementDomainsIn, over the story's sources and this new one).
        $candidate = (new ArticleSource(array_intersect_key($data, array_flip(['url', 'publisher', 'source_type'])) + ['on_movement_site' => $onMovementSite]))
            ->forceFill(['movement_mark_by' => $markBy]);
        $existing = $article->sourceRecords()->get();
        // One list for every check below, so the pages it shows unlinked are worked out once (third review of PR 64, F3).
        $all = collect([$candidate, ...$existing]);
        $movementDomains = ArticleSource::movementDomainsIn($all);
        // The page's address is a link readers follow: it may not name a movement's website in its path, query or host
        // ("https://punchng.com/live?via=ipob.org"; round 8 of PR 62, PublicCopy::namedInAddress, as for a public copy).
        if (filled($data['url'] ?? null) && ($named = PublicCopy::namedInAddress((string) $data['url'], ArticleSource::readerAddresses($movementDomains))) !== null) {
            throw ValidationException::withMessages(['url' => 'This address names the website '.$named.', which is run by a separatist or autonomist movement, in its path, query or name. Give the page\'s address without it (leave out tracking or "via" parts).']);
        }
        // The title, publisher and "carried by" are shown to readers as plain text: never a movement's address, nor the
        // address of a source readers see unlinked (ReaderText, the one check for text readers see).
        $reader = ReaderText::forSources($all);
        foreach (['title' => 'The title', 'publisher' => '"Publisher or originator"'] as $field => $label) {
            if (filled($data[$field] ?? null) && ($named = $reader->named((string) $data[$field])) !== null) {
                throw ValidationException::withMessages([$field => $label.' is shown to readers, but it names '.$reader->label($named).'. Leave the address out.']);
            }
        }
        // The page of a source the story already shows unlinked is never a link either, whatever this source is (follow-up
        // review of PR 62, item 4: a media report given the address of the movement's post). The page would show it
        // unlinked anyway (ArticleSource::isShownUnlinked); refusing it tells the editor why.
        if (filled($data['url'] ?? null) && ! $candidate->unlinkedOnItsOwn($movementDomains) && $candidate->isShownUnlinked($all, $movementDomains)) {
            $page = ReaderText::forSources($existing)->named((string) $data['url']);
            throw ValidationException::withMessages(['url' => 'This is the address of a source of this story that readers see unlinked'.($page !== null ? ' ('.$page.')' : '').', so it is never shown as a link. Leave the address out: readers can find the page from the details of that source.']);
        }
        if (filled($data['public_url'] ?? null) && ($problem = PublicCopy::problem((string) $data['public_url'], $data['url'] ?? null, $movementDomains)) !== null) {
            throw ValidationException::withMessages(['public_url' => 'This public copy cannot be linked: '.$problem.'.']);
        }
        // Nor the page of another source the story shows unlinked (follow-up review of PR 62, P2).
        if (filled($data['public_url'] ?? null) && ArticleSource::onUnlinkedPage((string) $data['public_url'], $all, $movementDomains)) {
            $page = $reader->named((string) $data['public_url']);
            throw ValidationException::withMessages(['public_url' => 'This public copy cannot be linked: it is the address of a source of this story that readers see unlinked'.($page !== null ? ' ('.$page.')' : '').'.']);
        }
        // "Carried by" is shown to readers as plain text ("as carried by ..."): the checks the newsroom applies to an
        // outlet (EditorialGates G7 and G1): no markup, address or Markdown; no movement's address; not too long; and not
        // a name of a movement, whose own website is never named as a carrying outlet.
        if (filled($data['outlet'] ?? null)) {
            $outlet = (string) $data['outlet'];
            $why = TextChecks::plainTextProblem($outlet)
                ?? (($named = $reader->named($outlet)) !== null ? 'it names '.$reader->label($named) : null)
                ?? (TextChecks::wordCount($outlet) > (int) config('newsroom_api.gates.outlet_max_words') ? 'it is longer than '.(int) config('newsroom_api.gates.outlet_max_words').' words' : null)
                ?? (DeskSections::watchedIn($outlet) !== [] ? 'it names a movement; leave it empty when the statement is on the movement\'s own website' : null);
            if ($why !== null) {
                throw ValidationException::withMessages(['outlet' => '"Carried by" is shown to readers as plain text, but '.$why.'.']);
            }
        }

        // A "Yes" that makes a website a movement's must not leave its address in what readers see about the story's
        // other sources, each checked only when it was saved (final review of 49161a7).
        $withheld = self::textsNamingNewMovementSite($article, $existing, ArticleSource::movementDomainsIn($existing), $movementDomains);

        $source = $article->sourceRecords()->make($data + ['position' => (int) $article->sourceRecords()->max('position') + 1, 'on_movement_site' => $onMovementSite]);
        $source->forceFill(['movement_mark_by' => $markBy])->save();
        $this->workflow->snapshot($request->user(), $article->fresh(), 'source_added');
        $this->audit->record('article.source_added', $article, ['source' => $source->id]);
        $this->bumpIfPublic($article);

        return back()->with('message', 'Source added.'.self::withheldNote($withheld));
    }

    /**
     * Whether a source a person adds is on a movement's own website (MV-10: such a website is never linked, nor any page
     * of it, nor a "public copy" on it), and who set the mark. Final review of 3dbdfbe: nothing is guessed from a typed
     * name. Staff answer instead:
     * - the known movement list (config): a statement there, or a source there that staff say is on it, is a rule mark
     *   (mark by null, never removable);
     * - staff answer "Yes" (on_movement_site=1) to "Is this website run by the movement?": a staff mark (removable before
     *   approval), refused on a known independent outlet's website (IndependentOutlets);
     * - a movement's statement, or a source of any type whose publisher names a watched movement, on a website that is
     *   not on the known list, a shared host or an independent outlet (ArticleSource::needsMovementSiteAnswer; final
     *   review of f0f844a): the save is refused until staff answer Yes or No. "No" (on_movement_site=0) marks nothing;
     *   the source itself is still shown unlinked;
     * - a movement statement elsewhere ("No", or a shared host) is a reprint (false: the outlet's other pages stay
     *   linked, round 2 finding 11).
     * Null (not known) otherwise, which counts as not marked.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: bool|null, 1: string|null}
     */
    private static function movementSiteMark(array $data): array
    {
        $url = isset($data['url']) ? (string) $data['url'] : null;
        $host = $url !== null ? parse_url($url, PHP_URL_HOST) : null;
        $onKnownHost = is_string($host) && DeskSections::isMovementHost($host);
        $answered = array_key_exists('on_movement_site', $data) && $data['on_movement_site'] !== null && $data['on_movement_site'] !== '';
        $yes = $answered && filter_var($data['on_movement_site'], FILTER_VALIDATE_BOOLEAN);
        $statement = $data['source_type'] === 'movement_statement';
        if ($onKnownHost && ($yes || $statement)) {
            return [true, null];
        }
        if ($yes) {
            self::refuseMarkOnIndependentOutlet($url);

            return [true, 'staff'];
        }
        if (! $answered && ArticleSource::needsMovementSiteAnswer((string) $data['source_type'], isset($data['publisher']) ? (string) $data['publisher'] : null, $url)) {
            throw ValidationException::withMessages(['on_movement_site' => ($statement ? 'This is a movement\'s statement.' : 'The publisher names a movement.').' Say whether this website is run by the movement: "Yes", or "No, it is an independent or official website". We do not guess from the name.']);
        }

        return [$statement ? false : null, null];
    }

    /**
     * Final review of 49161a7 (MV-10, the order things are added in): a mark that makes a website a movement's must not
     * leave that website's address in text readers see about the story's sources (title, publisher, "carried by"), which
     * was checked only when each source was saved. Before the story is public such a source can be removed and added again,
     * so the mark is refused, naming the sources to edit first. Once the story is public its sources cannot be removed,
     * and refusing would keep a movement's website a link; so the mark is set and the page withholds that text
     * (ArticleSource::readerText()). Returns the sources whose text the page withholds.
     *
     * @param  iterable<ArticleSource>  $sources  the story's sources the mark does not add
     * @param  list<string>  $before  ArticleSource::movementDomainsIn() of the story's sources without the mark
     * @param  list<string>  $after  the same with the mark
     * @return list<string>
     */
    private static function textsNamingNewMovementSite(Article $article, iterable $sources, array $before, array $after): array
    {
        $new = array_values(array_diff($after, $before, ArticleSource::readerAddresses([])));
        $named = ArticleSource::textsNaming($sources, $new);
        if ($named !== [] && ! $article->isVisible()) {
            throw ValidationException::withMessages(['on_movement_site' => 'This website cannot be marked as a movement\'s yet: its address ('
                .implode(', ', $new).') is in text shown to readers about '.(count($named) === 1 ? 'this source' : 'these sources').': '
                .implode('; ', $named).'. Remove '.(count($named) === 1 ? 'it' : 'them').' and add '.(count($named) === 1 ? 'it' : 'them')
                .' again without the address, then mark the website.']);
        }

        return $named;
    }

    /** @param  list<string>  $withheld */
    private static function withheldNote(array $withheld): string
    {
        return $withheld === [] ? '' : ' The story is public, so its sources stay; readers no longer see the movement website\'s address in: '
            .implode('; ', $withheld).'. Add a correction if the change matters to readers.';
    }

    /** A staff mark is refused on a known independent outlet's website: readers would be told it is run by a movement. */
    private static function refuseMarkOnIndependentOutlet(?string $url): void
    {
        if ($url !== null && ($outlet = IndependentOutlets::of($url)) !== null) {
            throw ValidationException::withMessages(['on_movement_site' => $outlet.' is a known independent news outlet, not a movement\'s own website. Answer "No"; for a movement\'s statement it carried, use "Carried by".']);
        }
    }

    /**
     * Staff set or clear the mark "on a movement's own website" on a source (reviews of 7639314, 23ca2da and 3dbdfbe).
     * Setting it is allowed at any time, because it only takes links away (refused on a known independent outlet's
     * website). Staff may clear only a mark staff added: a mark that follows from a rule (ArticleSource::markedByRule():
     * the newsroom's outlet mark, the known list) can never be removed. A staff mark cannot be cleared once the story is approved or public either, because the mark
     * is not part of the content hash (approvals given before this change stay valid); add a correction instead.
     */
    public function markSourceMovementSite(Request $request, ArticleSource $source): RedirectResponse
    {
        $article = Article::query()->findOrFail($source->article_id);
        Gate::authorize('manageSources', $article);
        $data = $request->validate(['on_movement_site' => ['required', 'boolean']]);
        $mark = filter_var($data['on_movement_site'], FILTER_VALIDATE_BOOLEAN);
        $withheld = [];
        if ($mark) {
            if ($source->isMarkedMovementSite()) {
                return back()->with('message', 'This source is already marked as on a movement\'s own website.');
            }
            self::refuseMarkOnIndependentOutlet($source->url);
            $siblings = $article->sourceRecords()->get();
            $marked = (clone $source)->forceFill(['on_movement_site' => true, 'movement_mark_by' => 'staff']);
            $withheld = self::textsNamingNewMovementSite($article, $siblings, ArticleSource::movementDomainsIn($siblings), ArticleSource::movementDomainsIn([$marked, ...$siblings]));
            $source->forceFill(['on_movement_site' => true, 'movement_mark_by' => 'staff'])->save();
        } else {
            if ($source->markedByRule()) {
                throw ValidationException::withMessages(['on_movement_site' => 'This mark cannot be removed: the website is on the list of movement websites, or the mark was set by the newsroom or before staff were asked, and removing it could make a movement\'s website a link. Readers are told only that the source is not linked.']);
            }
            if ($source->on_movement_site !== true) {
                return back()->with('message', 'This source is not marked.');
            }
            if ($article->isVisible() || $this->workflow->validApprovalFor($article, $article->currentContentHash()) !== null) {
                throw ValidationException::withMessages(['on_movement_site' => 'This mark cannot be removed once the story is approved or public. Add a correction instead.']);
            }
            $source->forceFill(['on_movement_site' => null, 'movement_mark_by' => null])->save();
        }
        $this->workflow->snapshot($request->user(), $article->fresh(), $mark ? 'source_marked_movement_site' : 'source_unmarked_movement_site');
        $this->audit->record($mark ? 'article.source_marked_movement_site' : 'article.source_unmarked_movement_site', $article, ['source' => $source->id]);
        $this->bumpIfPublic($article);

        return back()->with('message', $mark ? 'Source marked as on a movement\'s own website.'.self::withheldNote($withheld) : 'Mark removed.');
    }

    public function verifySource(Request $request, ArticleSource $source): RedirectResponse
    {
        Gate::authorize('articles.verify-sources');
        $data = $request->validate(['verification_note' => ['required', 'string', 'max:2000']]);

        $source->update(['verified_by' => $request->user()->id, 'verified_at' => now(), 'verification_note' => $data['verification_note']]);
        $this->audit->record('article.source_verified', $source->article, ['source' => $source->id]);
        $this->bumpIfPublic($source->article);

        return back()->with('message', 'Source marked as verified.');
    }

    public function destroySource(ArticleSource $source): RedirectResponse
    {
        $article = Article::query()->findOrFail($source->article_id);
        Gate::authorize('update', $article);
        if ($article->isVisible()) {
            throw ValidationException::withMessages(['source' => 'Sources on a public article cannot be removed. Add a correction instead.']);
        }
        $source->delete();
        $this->workflow->snapshot(request()->user(), $article->fresh(), 'source_removed');
        $this->audit->record('article.source_removed', $article, ['source' => $source->id]);

        return back()->with('message', 'Source removed.');
    }

    public function saveFactCheck(Request $request, Article $article): RedirectResponse
    {
        // Who may change a verdict, and that a change needs a second person's sign-off: ArticleWorkflow (SEC-M2).
        abort_unless($this->workflow->mayEditFactCheck($request->user(), $article), 403);
        abort_unless($article->kind === ArticleKind::FactCheck, 422, 'This article is not a fact check.');

        $data = $request->validate([
            'claim' => ['required', 'string', 'max:2000'],
            'claimant' => ['required', 'string', 'max:160'],
            'claim_date' => ['nullable', 'date', 'before_or_equal:today'],
            'claim_url' => ['nullable', 'url:https,http', 'max:2048'],
            'rating' => ['required', Rule::enum(FactCheckRating::class)],
            'rating_explanation' => ['required', 'string', 'max:3000'],
        ]);
        // The verdict box is shown to readers and put in the page's ClaimReview data: its text never names a movement
        // website's address or the page of a source readers see unlinked, and "where the claim was made" is a link, so it
        // is never on such a website or page, nor names one in its path or query (follow-up review of PR 62, item 1;
        // ReaderText, the one check for text readers see, also applied when the verdict is shown).
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        foreach (['claim' => 'The claim', 'claimant' => '"Who made the claim"', 'rating_explanation' => 'The explanation'] as $field => $label) {
            if (($named = $reader->named((string) $data[$field])) !== null) {
                throw ValidationException::withMessages([$field => $label.' is shown to readers, but it names '.$reader->label($named).'. Leave the address out.']);
            }
        }
        if (filled($data['claim_url'] ?? null) && ! $reader->mayLink((string) $data['claim_url'])) {
            $named = $reader->named((string) $data['claim_url']);
            throw ValidationException::withMessages(['claim_url' => 'This address is shown to readers as a link ("where the claim was made"), but it '
                .($named !== null ? 'names '.$reader->label($named) : 'names a movement\'s website in its path, query or name')
                .'. We never link to it: leave it empty; readers are told who made the claim and when.']);
        }

        // Any change to the verdict clears an earlier sign-off; readers see it once someone else signs it off.
        $this->workflow->saveFactCheck($request->user(), $article, $data);

        return back()->with('message', 'Fact-check verdict saved. Readers see it once a fact-checker or editor other than you and the author signs it off.');
    }

    public function signOffFactCheck(Request $request, Article $article): RedirectResponse
    {
        $data = $request->validate(['verdict' => ['nullable', 'string', 'max:64']]);
        $this->workflow->signOffFactCheck($request->user(), $article, $data['verdict'] ?? null);

        return back()->with('message', 'Verdict signed off.');
    }

    public function storeLiveUpdate(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('postLiveUpdate', $article);
        abort_unless($article->kind === ArticleKind::Live, 422, 'This article is not live coverage.');
        if ($article->live_ended_at !== null) {
            throw ValidationException::withMessages(['body' => 'Live coverage has ended for this article.']);
        }

        $data = $request->validate([
            'headline' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
            'pinned' => ['nullable', 'boolean'],
        ]);
        // An update is published at once, its links are live and its headline goes into the page's data: never a movement
        // website's address, nor the page of a source readers see unlinked (follow-up review of PR 62, item 2; ReaderText,
        // also applied when the update is shown).
        $reader = ReaderText::forSources($article->sourceRecords()->get());
        foreach (['headline' => 'The headline', 'body' => 'The update'] as $field => $label) {
            // The text is checked as written and, for the Markdown body, as readers see it once drawn (P3).
            if (filled($data[$field] ?? null) && ($named = $field === 'body' ? $reader->namedInMarkdown((string) $data[$field]) : $reader->named((string) $data[$field])) !== null) {
                throw ValidationException::withMessages([$field => $label.' is shown to readers, but it names '.$reader->label($named).'. Leave the address out, and do not link to it.']);
            }
        }

        $update = LiveUpdate::create([
            'article_id' => $article->id,
            'user_id' => $request->user()->id,
            'headline' => $data['headline'] ?? null,
            'body' => $data['body'],
            'pinned' => (bool) ($data['pinned'] ?? false),
            'posted_at' => now(),
        ]);
        Article::query()->whereKey($article->id)->update(['content_updated_at' => now()]);
        $this->workflow->snapshot($request->user(), $article->fresh(), 'live_update');
        $this->audit->record('article.live_update', $article, ['update' => $update->id]);
        $this->bumpIfPublic($article);

        return back()->with('message', 'Live update posted.');
    }

    public function endLive(Article $article): RedirectResponse
    {
        Gate::authorize('endLive', $article);
        Article::query()->whereKey($article->id)->update(['live_ended_at' => now()]);
        $this->audit->record('article.live_ended', $article);
        $this->bumpIfPublic($article);

        return back()->with('message', 'Live coverage marked as ended.');
    }

    private function bumpIfPublic(Article $article): void
    {
        if ($article->status->isPublicState()) {
            $this->cache->bump();
        }
    }
}
