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
        ]);
        // A public copy is a link readers may follow beside a source shown unlinked (Services\Newsroom\PublicCopy): never a
        // movement's website, never the source's own website. Movement websites by the same rule the page uses
        // (ArticleSource::movementDomainsIn, over the story's sources and this new one).
        $candidate = new ArticleSource(array_intersect_key($data, array_flip(['url', 'publisher', 'source_type'])));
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

        // Round 2, finding 11: a movement statement a person adds is on the movement's own site only when its host is a
        // known movement website; otherwise it is a reprint and the outlet's other pages stay linked.
        $host = isset($data['url']) ? parse_url((string) $data['url'], PHP_URL_HOST) : null;
        $onMovementSite = $data['source_type'] === 'movement_statement' ? (is_string($host) && DeskSections::isMovementHost($host)) : null;
        $source = $article->sourceRecords()->create($data + ['position' => (int) $article->sourceRecords()->max('position') + 1, 'on_movement_site' => $onMovementSite]);
        $this->workflow->snapshot($request->user(), $article->fresh(), 'source_added');
        $this->audit->record('article.source_added', $article, ['source' => $source->id]);
        $this->bumpIfPublic($article);

        return back()->with('message', 'Source added.');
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

        return back()->with('message', 'Fact-check verdict saved. It needs sign-off by a fact-checker or editor other than the author.');
    }

    public function signOffFactCheck(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('factCheck', $article);
        $check = $article->factCheck;
        abort_if($check === null, 422, 'There is no verdict to sign off.');

        $check->update(['checked_by' => $request->user()->id, 'checked_at' => now()]);
        $this->audit->record('article.fact_check_signed_off', $article, ['rating' => $check->rating->value]);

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
