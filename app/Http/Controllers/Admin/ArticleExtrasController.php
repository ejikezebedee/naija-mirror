<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleKind;
use App\Enums\FactCheckRating;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\Correction;
use App\Models\FactCheck;
use App\Models\LiveUpdate;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\IndependentOutlets;
use App\Services\Newsroom\MovementChecks;
use App\Services\Newsroom\PublicCopy;
use App\Services\Newsroom\TextChecks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        $correction = Correction::create($data + ['article_id' => $article->id, 'user_id' => $request->user()->id, 'published_at' => now()]);
        // A correction is a content change for readers and search engines (dateModified).
        Article::query()->whereKey($article->id)->update(['content_updated_at' => now()]);
        $this->audit->record('article.correction_added', $article, ['type' => $correction->type]);
        $this->cache->bump();

        return back()->with('message', Correction::TYPES[$data['type']].' published on the article.');
    }

    public function storeSource(Request $request, Article $article): RedirectResponse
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
        $candidate = new ArticleSource(array_intersect_key($data, array_flip(['url', 'publisher', 'source_type'])) + ['on_movement_site' => $onMovementSite, 'movement_mark_by' => $markBy]);
        $movementDomains = ArticleSource::movementDomainsIn([$candidate, ...$article->sourceRecords()->get()]);
        if (filled($data['public_url'] ?? null) && ($problem = PublicCopy::problem((string) $data['public_url'], $data['url'] ?? null, $movementDomains)) !== null) {
            throw ValidationException::withMessages(['public_url' => 'This public copy cannot be linked: '.$problem.'.']);
        }
        // "Carried by" is shown to readers as plain text ("as carried by ..."): the checks the newsroom applies to an
        // outlet (EditorialGates G7 and G1): no markup, address or Markdown; no movement's address; not too long; and not
        // a name of a movement, whose own website is never named as a carrying outlet.
        if (filled($data['outlet'] ?? null)) {
            $outlet = (string) $data['outlet'];
            $why = TextChecks::plainTextProblem($outlet)
                ?? (($named = MovementChecks::namedAddress($outlet, [...array_map('strval', (array) config('autonomist_movements.movement_domains', [])), ...$movementDomains])) !== null
                    ? 'it names the address of a movement\'s website ('.$named.')' : null)
                ?? (TextChecks::wordCount($outlet) > (int) config('newsroom_api.gates.outlet_max_words') ? 'it is longer than '.(int) config('newsroom_api.gates.outlet_max_words').' words' : null)
                ?? (DeskSections::watchedIn($outlet) !== [] ? 'it names a movement; leave it empty when the statement is on the movement\'s own website' : null);
            if ($why !== null) {
                throw ValidationException::withMessages(['outlet' => '"Carried by" is shown to readers as plain text, but '.$why.'.']);
            }
        }

        $source = $article->sourceRecords()->create($data + ['position' => (int) $article->sourceRecords()->max('position') + 1, 'on_movement_site' => $onMovementSite, 'movement_mark_by' => $markBy]);
        $this->workflow->snapshot($request->user(), $article->fresh(), 'source_added');
        $this->audit->record('article.source_added', $article, ['source' => $source->id]);
        $this->bumpIfPublic($article);

        return back()->with('message', 'Source added.');
    }

    /**
     * Whether a source a person adds is on a movement's own website (reviews of 7639314 and 23ca2da, MV-10: such a
     * website is never linked, nor any page of its exact host, nor a "public copy" on it), and who set the mark:
     * - by rule (mark by null, never removable): a movement statement whose host is a known movement website (config;
     *   otherwise it is a reprint and the outlet's other pages stay linked, round 2 finding 11), and a media report or
     *   "other" source whose publisher names a watched movement ("Radio Biafra"): for those the publisher is the website's
     *   own name, as the newsroom's outlet is (DeskSections::outletNamesMovement). Interviews, official records,
     *   documents and datasets are not marked by a name, because there the publisher may be the person interviewed or
     *   quoted;
     * - never on a known independent outlet's website (IndependentOutlets, review of 8e29deb): a media report on the BBC
     *   whose publisher is "Nnamdi Kanu" is shown unlinked itself, but the BBC is not marked; the box is refused there;
     * - by staff ("staff", removable before approval): the "This source is on a movement's own website" box.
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
        $ticked = filter_var($data['on_movement_site'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($onKnownHost && ($ticked || $data['source_type'] === 'movement_statement')) {
            return [true, null];
        }
        if ($url !== null && IndependentOutlets::of($url) !== null) {
            if ($ticked) {
                self::refuseMarkOnIndependentOutlet($url);
            }

            return [$data['source_type'] === 'movement_statement' ? false : null, null];
        }
        if (ArticleSource::namedByPublisher((string) $data['source_type'], (string) ($data['publisher'] ?? ''))) {
            return [true, null];
        }
        if ($ticked) {
            return [true, 'staff'];
        }

        return [$data['source_type'] === 'movement_statement' ? false : null, null];
    }

    /** A staff mark is refused on a known independent outlet's website: readers would be told it is run by a movement. */
    private static function refuseMarkOnIndependentOutlet(?string $url): void
    {
        if ($url !== null && ($outlet = IndependentOutlets::of($url)) !== null) {
            throw ValidationException::withMessages(['on_movement_site' => $outlet.' is a known independent news outlet, not a movement\'s own website. Leave the box empty; for a movement\'s statement it carried, use "Carried by".']);
        }
    }

    /**
     * Staff set or clear the mark "on a movement's own website" on a source (reviews of 7639314 and 23ca2da). Setting it
     * is allowed at any time, because it only takes links away (refused on a known independent outlet's website). Staff
     * may clear only a mark staff added: a mark that follows from a rule (ArticleSource::markedByRule(): the newsroom's
     * outlet or a media report's publisher names a movement, a statement on a known movement website, the known list)
     * can never be removed. A staff mark cannot be cleared once the story is approved or public either, because the mark
     * is not part of the content hash (approvals given before this change stay valid); add a correction instead.
     */
    public function markSourceMovementSite(Request $request, ArticleSource $source): RedirectResponse
    {
        $article = Article::query()->findOrFail($source->article_id);
        Gate::authorize('manageSources', $article);
        $data = $request->validate(['on_movement_site' => ['required', 'boolean']]);
        $mark = filter_var($data['on_movement_site'], FILTER_VALIDATE_BOOLEAN);
        if ($mark) {
            if ($source->isMarkedMovementSite()) {
                return back()->with('message', 'This source is already marked as on a movement\'s own website.');
            }
            self::refuseMarkOnIndependentOutlet($source->url);
            $source->update(['on_movement_site' => true, 'movement_mark_by' => 'staff']);
        } else {
            if ($source->markedByRule()) {
                throw ValidationException::withMessages(['on_movement_site' => 'This mark follows from the rules (the publisher or outlet names a movement, or the website is on the list of movement websites) and cannot be removed.']);
            }
            if ($source->on_movement_site !== true) {
                return back()->with('message', 'This source is not marked.');
            }
            if ($article->isVisible() || $this->workflow->validApprovalFor($article, $article->currentContentHash()) !== null) {
                throw ValidationException::withMessages(['on_movement_site' => 'This mark cannot be removed once the story is approved or public. Add a correction instead.']);
            }
            $source->update(['on_movement_site' => null, 'movement_mark_by' => null]);
        }
        $this->workflow->snapshot($request->user(), $article->fresh(), $mark ? 'source_marked_movement_site' : 'source_unmarked_movement_site');
        $this->audit->record($mark ? 'article.source_marked_movement_site' : 'article.source_unmarked_movement_site', $article, ['source' => $source->id]);
        $this->bumpIfPublic($article);

        return back()->with('message', $mark ? 'Source marked as on a movement\'s own website.' : 'Mark removed.');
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
        abort_unless($request->user()->can('update', $article) || $request->user()->canAccess('articles.fact-check'), 403);
        abort_unless($article->kind === ArticleKind::FactCheck, 422, 'This article is not a fact check.');

        $data = $request->validate([
            'claim' => ['required', 'string', 'max:2000'],
            'claimant' => ['required', 'string', 'max:160'],
            'claim_date' => ['nullable', 'date', 'before_or_equal:today'],
            'claim_url' => ['nullable', 'url:https,http', 'max:2048'],
            'rating' => ['required', Rule::enum(FactCheckRating::class)],
            'rating_explanation' => ['required', 'string', 'max:3000'],
        ]);

        // Any change to the verdict invalidates an earlier sign-off.
        $check = FactCheck::query()->updateOrCreate(['article_id' => $article->id], $data + ['checked_by' => null, 'checked_at' => null]);
        $this->audit->record('article.fact_check_saved', $article, ['rating' => $check->rating->value]);
        $this->bumpIfPublic($article);

        return back()->with('message', 'Fact-check verdict saved. It needs sign-off by a fact-checker or editor other than the author.');
    }

    public function signOffFactCheck(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('factCheck', $article);
        $check = $article->factCheck;
        abort_if($check === null, 422, 'There is no verdict to sign off.');

        $check->update(['checked_by' => $request->user()->id, 'checked_at' => now()]);
        $this->audit->record('article.fact_check_signed_off', $article, ['rating' => $check->rating->value]);
        $this->bumpIfPublic($article);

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
