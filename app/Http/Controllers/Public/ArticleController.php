<?php

namespace App\Http\Controllers\Public;

use App\Enums\ArticleStatus;
use App\Models\AdPlacement;
use App\Models\Article;
use App\Models\Setting;
use App\Services\Analytics\BotDetector;
use App\Services\Content\ContentRenderer;
use App\Services\ContentCache;
use App\Services\Seo\SchemaBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

class ArticleController
{
    public function __construct(
        private readonly ContentRenderer $renderer,
        private readonly SchemaBuilder $schema,
        private readonly ContentCache $cache,
    ) {}

    public function show(Request $request, string $slug, BotDetector $bots): View
    {
        $article = Article::query()->visible()->where('slug', $slug)
            ->with(['category.parent', 'author', 'tags', 'corrections', 'sourceRecords', 'liveUpdates.author', 'factCheck', 'leadMedia', 'audio'])
            ->first();

        if ($article === null) {
            // Archived articles are gone on purpose (410) rather than missing (404).
            $archived = Article::query()->where('slug', $slug)->where('status', ArticleStatus::Archived->value)->exists();
            abort($archived ? 410 : 404);
        }

        if ($request->isMethod('GET')) {
            $this->countRequest($article, $bots->isBot($request->userAgent()));
        }

        $related = $this->cache->remember('related:'.$article->id, function () use ($article) {
            $tagIds = $article->tags->pluck('id');
            $base = fn () => Article::query()->visible()->with(['category.parent', 'author', 'leadMedia', 'audio'])->whereKeyNot($article->id)->latest('publish_at');
            $byTag = $tagIds->isEmpty() ? collect() : $base()->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tagIds))->limit(4)->get();

            return $byTag->concat($base()->where('category_id', $article->category_id)->whereNotIn('id', $byTag->pluck('id'))->limit(4 - $byTag->count())->get());
        });

        $commentsOpen = $article->comments_enabled && Setting::get('features.comments', false);

        return view('article', [
            'article' => $article,
            'bodyHtml' => $this->renderer->renderArticle($article),
            'related' => $related,
            'schema' => $this->schema->article($article),
            'preview' => null,
            'commentsOpen' => $commentsOpen,
            'comments' => $commentsOpen ? $article->comments()->where('status', 'approved')->latest()->limit(100)->get() : collect(),
            'placement' => $this->cache->remember('placement:article-inline', fn () => ['p' => AdPlacement::query()->with('media')->where('key', 'article-inline')->where('enabled', true)->first()], 300, 3600)['p'],
        ]);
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
