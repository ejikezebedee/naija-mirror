<?php

namespace App\Http\Controllers\Public;

use App\Enums\ArticleStatus;
use App\Models\AdPlacement;
use App\Models\Article;
use App\Models\Comment;
use App\Models\CommentThread;
use App\Models\Setting;
use App\Services\Analytics\BotDetector;
use App\Services\Comments\CommentGuard;
use App\Services\Content\ContentRenderer;
use App\Services\ContentCache;
use App\Services\Seo\SchemaBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use Throwable;

class ArticleController
{
    public function __construct(
        private readonly ContentRenderer $renderer,
        private readonly SchemaBuilder $schema,
        private readonly ContentCache $cache,
    ) {}

    public function show(Request $request, string $slug, BotDetector $bots): View|RedirectResponse
    {
        $article = Article::query()->visible()->where('slug', $slug)
            ->with(['category.parent', 'author', 'tags', 'corrections', 'sourceRecords', 'liveUpdates.author', 'factCheck', 'leadMedia', 'audio'])
            ->first();

        if ($article === null) {
            // An earlier address of a story forwards to its current one.
            if ($moved = self::movedTo($slug)) {
                return redirect()->to(self::withQuery($moved, $request), 301);
            }
            // Archived articles are gone on purpose (410) rather than missing (404).
            $archived = Article::query()->where('slug', $slug)->where('status', ArticleStatus::Archived->value)->exists();
            abort($archived ? 410 : 404);
        }

        // Sorting, paging or replying to comments reloads the page, and so does the way back from the comment and
        // report forms: none of that is another reading of the story.
        if ($request->isMethod('GET') && ! $request->hasAny(['comments', 'cpage', 'reply']) && ! self::backFromCommentForms($request)) {
            $this->countRequest($article, $bots->isBot($request->userAgent()));
        }

        $related = $this->cache->remember('related:'.$article->id, function () use ($article) {
            $tagIds = $article->tags->pluck('id');
            $base = fn () => Article::query()->visible()->with(['category.parent', 'author', 'leadMedia', 'audio'])->whereKeyNot($article->id)->latest('publish_at');
            $byTag = $tagIds->isEmpty() ? collect() : $base()->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tagIds))->limit(4)->get();

            return $byTag->concat($base()->where('category_id', $article->category_id)->whereNotIn('id', $byTag->pluck('id'))->limit(4 - $byTag->count())->get());
        });

        $commentsOpen = $article->comments_enabled && Setting::get('features.comments', false);

        return view('article', $this->commentData($request, $article, $commentsOpen) + [
            'article' => $article,
            'bodyHtml' => $this->renderer->renderArticle($article),
            'related' => $related,
            'schema' => $this->schema->article($article),
            'preview' => null,
            'placement' => $this->cache->remember('placement:article-inline', fn () => ['p' => AdPlacement::query()->with('media')->where('key', 'article-inline')->where('enabled', true)->first()], 300, 3600)['p'],
        ]);
    }

    /**
     * Published comments (newest or oldest first, replies under their comment), and a fresh signed form
     * token. Comments are read on every request and never cached, so moderation shows at once and a
     * comment never changes the site-wide cache version.
     *
     * @return array<string, mixed>
     */
    private function commentData(Request $request, Article $article, bool $open): array
    {
        if (! $open) {
            return ['commentsOpen' => false, 'comments' => collect()];
        }
        $order = $request->query('comments') === 'oldest' ? 'oldest' : 'newest';
        $closed = CommentThread::isClosed($article);
        $comments = Comment::query()->approved()->where('article_id', $article->id)->whereNull('parent_id')
            ->with(['replies' => fn ($q) => $q->where('status', Comment::APPROVED)->oldest()])
            ->orderBy('created_at', $order === 'oldest' ? 'asc' : 'desc')->orderBy('id', $order === 'oldest' ? 'asc' : 'desc')
            ->paginate(max(5, (int) config('comments.per_page', 30)), ['*'], 'cpage')->withQueryString()->fragment('comments');
        // The comment being replied to: from ?reply=ID, or kept from a reply the server sent back for correction.
        $reply = $request->old('parent_id', $request->query('reply'));
        $replyTo = $closed || ! is_scalar($reply) || ! ctype_digit((string) $reply) ? null : Comment::query()->approved()
            ->where('article_id', $article->id)->whereNull('parent_id')->find((int) $reply);

        return [
            'commentsOpen' => true,
            'commentsClosed' => $closed,
            'comments' => $comments,
            'commentTotal' => Comment::query()->approved()->where('article_id', $article->id)->count(),
            'commentOrder' => $order,
            'replyTo' => $replyTo,
            // Signed form token for the comment form and the report forms (reports stay possible when closed).
            'commentToken' => app(CommentGuard::class)->issueToken($article),
        ];
    }

    /**
     * The comment and report forms always send the reader back to the story with a message for them (CommentController:
     * the "comment" message, or the "comment"/"report" error lists), which lasts for exactly this one page view.
     */
    private static function backFromCommentForms(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $errors = $request->session()->get('errors');

        return $request->session()->has('comment')
            || ($errors instanceof ViewErrorBag && ($errors->hasBag('comment') || $errors->hasBag('report')));
    }

    /** Old /article/<slug> addresses: forward permanently to the story's current /news/ address. */
    public function legacy(Request $request, string $slug): RedirectResponse
    {
        $current = Article::query()->visible()->where('slug', $slug)->exists() ? route('article', $slug) : self::movedTo($slug);
        abort_if($current === null, 404);

        return redirect()->to(self::withQuery($current, $request), 301);
    }

    /** Keep ?utm_source=... and similar on forwarded links, so shared old links are still attributed. */
    private static function withQuery(string $url, Request $request): string
    {
        $query = $request->getQueryString();

        return $query ? $url.'?'.$query : $url;
    }

    /** Current address of the published article that once used this slug, if any. */
    private static function movedTo(string $slug): ?string
    {
        $articleId = DB::table('article_slug_history')->where('slug', $slug)->value('article_id');
        // Only published stories forward: an old address never reveals where an unpublished one now lives.
        $current = $articleId ? Article::query()->visible()->whereKey($articleId)->value('slug') : null;

        return $current ? route('article', $current) : null;
    }

    /** Signed, expiring preview link for one specific revision. */
    public function sharedPreview(Request $request, Article $article): View
    {
        abort_unless((int) $request->query('rev') === $article->revision, 410);
        abort_if($article->embargo_until?->isFuture(), 403);

        $article->load(['category.parent', 'author', 'tags', 'corrections', 'sourceRecords', 'liveUpdates.author', 'factCheck', 'leadMedia', 'audio']);

        return view('article', [
            'article' => $article,
            'bodyHtml' => $this->renderer->renderArticle($article),
            'related' => collect(),
            'schema' => [],
            'preview' => 'Confidential preview · not published · do not share',
            'commentsOpen' => false,
            'comments' => collect(),
        ]);
    }

    /** Aggregate per-article, per-day counter. No cookies, no visitor identifiers. */
    private function countRequest(Article $article, bool $bot): void
    {
        try {
            $day = now()->toDateString();
            DB::table('article_views')->insertOrIgnore(['article_id' => $article->id, 'day' => $day, 'views' => 0, 'bot_views' => 0]);
            $update = ['views' => DB::raw('views + 1')];
            if ($bot) {
                $update['bot_views'] = DB::raw('bot_views + 1');
            }
            DB::table('article_views')->where('article_id', $article->id)->where('day', $day)->update($update);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
