<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Media;
use App\Services\Content\ContentRenderer;
use Illuminate\Support\Facades\DB;

/**
 * Search checks for one story, shown to editors beside the story and summed up on the
 * SEO page. They are advice: nothing here holds, blocks or changes a story, and the
 * automatic newsroom publishes exactly as before (owner decision, 2026-12-13).
 *
 * Levels: "error" (shown as "Must fix": readers or Google get something broken or
 * misleading), "warn" ("Recommendation") and "info" ("Note").
 */
class ArticleSeoInspector
{
    public const TITLE_MAX = 65;

    public const DESCRIPTION_MIN = 70;

    public const DESCRIPTION_MAX = 170;

    public const THIN_WORDS = 250;

    public const DISCOVER_WIDTH = 1200;

    /** Phrases that promise more than a news headline should. Matched case-insensitively. */
    private const BAIT = ["you won't believe", 'you will not believe', 'will shock you', 'shocking', 'jaw-dropping', 'what happened next', 'mind-blowing', 'this is why', 'here is why you'];

    public const LABELS = ['error' => 'Must fix', 'warn' => 'Recommendation', 'info' => 'Note'];

    /**
     * @param  array{titleTaken?: bool, descriptionTaken?: bool, visibleSlugs?: array<string, mixed>}  $context
     *                                                                                                          Site-wide facts the SEO page already knows; when absent they are looked up.
     * @return list<array{0: string, 1: string}> [level, message]
     */
    public function inspect(Article $article, array $context = []): array
    {
        $issues = [];
        $title = self::searchTitle($article);
        $description = self::searchDescription($article);

        if ($title === '') {
            $issues[] = ['error', 'The story has no headline.'];
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $issues[] = ['warn', 'Title is '.mb_strlen($title).' characters; search results usually cut it after about 60. Add a shorter SEO title.'];
        }
        if ($title !== '' && ($context['titleTaken'] ?? $this->titleTaken($article, $title))) {
            $issues[] = ['error', 'Another public story has the same title. Give this one its own SEO title.'];
        }
        foreach ($this->baitSignals($title) as $signal) {
            $issues[] = ['warn', $signal];
        }

        if ($description === '') {
            $issues[] = ['warn', 'No meta description or standfirst: Google will pick a sentence from the page.'];
        } elseif (mb_strlen($description) < self::DESCRIPTION_MIN) {
            $issues[] = ['warn', 'Meta description is short ('.mb_strlen($description).' characters).'];
        } elseif (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $issues[] = ['warn', 'Meta description is long ('.mb_strlen($description).' characters).'];
        }
        if ($description !== '' && ($context['descriptionTaken'] ?? $this->descriptionTaken($article, $description))) {
            $issues[] = ['warn', 'Another public story has the same meta description.'];
        }

        if ($article->word_count > 0 && $article->word_count < self::THIN_WORDS && ! in_array($article->kind, [ArticleKind::Live, ArticleKind::Podcast], true)) {
            $issues[] = ['warn', 'Short story: '.$article->word_count.' words.'];
        }
        if (in_array($article->kind, [ArticleKind::News, ArticleKind::Analysis, ArticleKind::FactCheck, ArticleKind::Explainer], true)
            && blank($article->sources) && ! $this->hasSourceRecords($article)) {
            $issues[] = ['error', 'No sources cited.'];
        }

        $lead = $article->leadMedia;
        if (! $lead || ! $lead->isPublic()) {
            $issues[] = ['warn', 'No approved lead photo. A large photo helps the story show in Top stories and Discover.'];
        } else {
            if ($lead->width < self::DISCOVER_WIDTH) {
                $issues[] = ['warn', 'Lead photo is '.$lead->width.' px wide; Google Discover asks for at least '.self::DISCOVER_WIDTH.' px.'];
            }
            if (blank($lead->alt)) {
                $issues[] = ['warn', 'Lead photo has no alt text.'];
            }
            if (blank($lead->credit) || blank($lead->license)) {
                $issues[] = ['warn', 'Lead photo is missing its credit or licence.'];
            }
        }

        if (! $article->indexable) {
            $issues[] = ['info', 'Kept out of Google (noindex) by the newsroom.'];
        }
        if ($article->relationLoaded('tags') ? $article->tags->isEmpty() : ! $article->tags()->exists()) {
            $issues[] = ['info', 'No topic tags (tags power topic pages and related links).'];
        }

        foreach ($this->outgoingSlugs($article) as $slug) {
            if (! isset($context['visibleSlugs'][$slug]) && ! Article::query()->visible()->where('slug', $slug)->exists()) {
                $issues[] = ['error', 'Links to a story that is not public: /news/'.$slug];
            }
        }
        if ($article->body_format === 'markdown') {
            foreach (ContentRenderer::referencedMediaIds((string) $article->body) as $mediaId) {
                if (! Media::query()->whereKey($mediaId)->where('status', Media::APPROVED)->exists()) {
                    $issues[] = ['error', 'Body image media:'.$mediaId.' is not approved and will not display.'];
                }
            }
        }

        return $issues;
    }

    public static function searchTitle(Article $article): string
    {
        return trim((string) ($article->seo_title ?: $article->title));
    }

    public static function searchDescription(Article $article): string
    {
        return trim((string) ($article->seo_description ?: $article->excerpt));
    }

    /** @return list<string> slugs of stories this story links to, after following earlier addresses */
    public function outgoingSlugs(Article $article): array
    {
        $host = preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST), '#');
        preg_match_all('#\]\((?:https?://'.$host.')?/(?:news|article)/([a-z0-9-]+)#i', (string) $article->body, $m);
        $slugs = array_values(array_unique($m[1]));
        // A link to an earlier address forwards to the story's current one: check that story instead.
        $moved = $slugs === [] ? collect() : DB::table('article_slug_history')
            ->join('articles', 'articles.id', '=', 'article_slug_history.article_id')
            ->whereIn('article_slug_history.slug', $slugs)->pluck('articles.slug', 'article_slug_history.slug');

        return array_values(array_unique(array_map(fn ($slug) => $moved[$slug] ?? $slug, $slugs)));
    }

    /** @return list<string> */
    private function baitSignals(string $title): array
    {
        $signals = [];
        if (str_contains($title, '!')) {
            $signals[] = 'Headline uses an exclamation mark; news headlines read as more trustworthy without one.';
        }
        // Three or more shouted words in a row (acronyms like INEC or APC on their own are fine).
        if (preg_match('/\b\p{Lu}{2,}(?:\s+\p{Lu}{2,}){2,}\b/u', $title)) {
            $signals[] = 'Headline has several words in capitals.';
        }
        $lower = mb_strtolower($title);
        foreach (self::BAIT as $phrase) {
            if (str_contains($lower, $phrase)) {
                $signals[] = 'Headline uses "'.$phrase.'", which reads as clickbait. Say what happened instead.';
                break;
            }
        }

        return $signals;
    }

    private function titleTaken(Article $article, string $title): bool
    {
        return Article::query()->visible()->whereKeyNot($article->getKey() ?? 0)
            ->whereRaw("LOWER(TRIM(COALESCE(NULLIF(seo_title, ''), title))) = ?", [mb_strtolower($title)])->exists();
    }

    private function descriptionTaken(Article $article, string $description): bool
    {
        return Article::query()->visible()->whereKeyNot($article->getKey() ?? 0)
            ->whereRaw("LOWER(TRIM(COALESCE(NULLIF(seo_description, ''), excerpt))) = ?", [mb_strtolower($description)])->exists();
    }

    private function hasSourceRecords(Article $article): bool
    {
        if (isset($article->source_records_count)) {
            return $article->source_records_count > 0;
        }
        if (! $article->exists) {
            return false;
        }

        return $article->relationLoaded('sourceRecords') ? $article->sourceRecords->isNotEmpty() : $article->sourceRecords()->exists();
    }
}
