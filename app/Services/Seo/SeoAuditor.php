<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Redirect;
use App\Models\Setting;
use Illuminate\Support\Collection;

/**
 * Editorial SEO checks over public articles and site configuration. Findings are
 * advisory quality signals (Google Search Essentials, Article structured data
 * guidelines); passing them does not guarantee rankings.
 */
class SeoAuditor
{
    public const LIMIT = 3000;

    /** @return array{site: list<array{level:string,message:string}>, articles: Collection, scanned: int} */
    public function run(): array
    {
        $articles = Article::query()->visible()->with(['category', 'leadMedia', 'tags'])
            ->withCount(['sourceRecords'])
            ->latest('publish_at')->limit(self::LIMIT)->get();

        $titleCounts = $articles->countBy(fn (Article $a) => mb_strtolower(trim($a->seo_title ?: $a->title)));
        $descriptionCounts = $articles->countBy(fn (Article $a) => mb_strtolower(trim($a->seo_description ?: $a->excerpt)));
        $linkedSlugs = $this->internallyLinkedSlugs($articles);
        $visibleSlugs = $articles->pluck('slug')->flip();

        $findings = $articles->map(function (Article $article) use ($titleCounts, $descriptionCounts, $linkedSlugs, $visibleSlugs) {
            $issues = [];
            $title = trim($article->seo_title ?: $article->title);
            $description = trim($article->seo_description ?: $article->excerpt);

            if (mb_strlen($title) > 65) {
                $issues[] = ['warn', 'Title is '.mb_strlen($title).' characters; search results usually truncate after about 60.'];
            }
            if ($titleCounts[mb_strtolower($title)] > 1) {
                $issues[] = ['error', 'Duplicate title shared with another article.'];
            }
            if (mb_strlen($description) < 70) {
                $issues[] = ['warn', 'Meta description is short ('.mb_strlen($description).' characters).'];
            } elseif (mb_strlen($description) > 170) {
                $issues[] = ['warn', 'Meta description is long ('.mb_strlen($description).' characters).'];
            }
            if ($descriptionCounts[mb_strtolower($description)] > 1) {
                $issues[] = ['warn', 'Duplicate meta description.'];
            }
            if ($article->word_count > 0 && $article->word_count < 250 && $article->kind !== ArticleKind::Live) {
                $issues[] = ['warn', 'Thin content: '.$article->word_count.' words.'];
            }
            if (in_array($article->kind, [ArticleKind::News, ArticleKind::Analysis, ArticleKind::FactCheck, ArticleKind::Explainer], true)
                && $article->source_records_count === 0 && blank($article->sources)) {
                $issues[] = ['error', 'No sources cited.'];
            }
            $lead = $article->leadMedia;
            if (! $lead || ! $lead->isPublic()) {
                $issues[] = ['warn', 'No approved lead image (large images help eligibility for Top stories and Discover).'];
            } elseif ($lead->width < 1200) {
                $issues[] = ['warn', 'Lead image is narrower than 1200px.'];
            }
            if (! $article->indexable) {
                $issues[] = ['info', 'Marked noindex by the newsroom.'];
            }
            if ($article->tags->isEmpty()) {
                $issues[] = ['info', 'No topic tags (tags power topic pages and related links).'];
            }
            if (! isset($linkedSlugs[$article->slug])) {
                $issues[] = ['info', 'No other article links here (orphan page).'];
            }
            foreach ($this->outgoingSlugs($article) as $slug) {
                if (! isset($visibleSlugs[$slug]) && ! Article::query()->visible()->where('slug', $slug)->exists()) {
                    $issues[] = ['error', 'Links to an article that is not public: /news/'.$slug];
                }
            }
            if ($article->body_format === 'markdown') {
                foreach (\App\Services\Content\ContentRenderer::referencedMediaIds((string) $article->body) as $mediaId) {
                    if (! Media::query()->whereKey($mediaId)->where('status', Media::APPROVED)->exists()) {
                        $issues[] = ['error', 'Body image media:'.$mediaId.' is not approved and will not display.'];
                    }
                }
            }

            return ['article' => $article, 'issues' => $issues];
        })->filter(fn ($row) => $row['issues'] !== [])
            ->sortByDesc(fn ($row) => count(array_filter($row['issues'], fn ($i) => $i[0] === 'error')) * 10 + count($row['issues']))
            ->values();

        return ['site' => $this->siteChecks(), 'articles' => $findings, 'scanned' => $articles->count()];
    }

    /** @return list<array{level:string,message:string}> */
    private function siteChecks(): array
    {
        $checks = [];
        $checks[] = config('site.indexable')
            ? ['ok', 'Indexing is enabled (robots.txt allows crawling, pages are index,follow).']
            : ['info', 'Indexing is disabled (SITE_INDEXABLE=false). Correct for development and staging; enable only at approved launch.'];
        if (blank(Setting::get('publisher.legal_name'))) {
            $checks[] = ['error', 'Publisher legal name is missing (publisher identity, About page, Organization markup).'];
        }
        if (blank(Setting::get('publisher.logo_media_id'))) {
            $checks[] = ['warn', 'No publisher logo set for Organization structured data.'];
        }
        foreach (['page.about' => 'About', 'page.editorial_policy' => 'Editorial policy', 'page.privacy' => 'Privacy notice', 'page.corrections_policy' => 'Corrections policy'] as $key => $label) {
            if (blank(Setting::get($key))) {
                $checks[] = ['error', $label.' text has not been approved and entered.'];
            }
        }
        if (blank(Setting::get('contact.editorial_email'))) {
            $checks[] = ['warn', 'No editorial contact email published.'];
        }
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $checks[] = ['warn', 'APP_URL is not https; canonical URLs and sitemaps will use http.'];
        }
        $empty = Category::query()->whereDoesntHave('articles', fn ($q) => $q->visible())->whereDoesntHave('children.articles', fn ($q) => $q->visible())->pluck('name');
        if ($empty->isNotEmpty()) {
            $checks[] = ['info', 'Sections with no public articles (served as noindex until they have reporting): '.$empty->implode(', ').'.'];
        }
        $chains = Redirect::query()->whereIn('target', Redirect::query()->pluck('source_path'))->count();
        if ($chains > 0) {
            $checks[] = ['warn', $chains.' redirect(s) point at another redirect (chain). Point them at the final URL.'];
        }

        return array_map(fn ($c) => ['level' => $c[0], 'message' => $c[1]], $checks);
    }

    /** @return array<string, true> slugs that receive at least one internal link from another article */
    private function internallyLinkedSlugs(Collection $articles): array
    {
        $linked = [];
        foreach ($articles as $article) {
            foreach ($this->outgoingSlugs($article) as $slug) {
                if ($slug !== $article->slug) {
                    $linked[$slug] = true;
                }
            }
        }

        return $linked;
    }

    /** @return list<string> */
    private function outgoingSlugs(Article $article): array
    {
        $host = preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST), '#');
        preg_match_all('#\]\((?:https?://'.$host.')?/(?:news|article)/([a-z0-9-]+)#i', (string) $article->body, $m);
        $slugs = array_values(array_unique($m[1]));
        // A link to an earlier address forwards to the story's current one: check that story instead.
        $moved = $slugs === [] ? collect() : \Illuminate\Support\Facades\DB::table('article_slug_history')
            ->join('articles', 'articles.id', '=', 'article_slug_history.article_id')
            ->whereIn('article_slug_history.slug', $slugs)->pluck('articles.slug', 'article_slug_history.slug');

        return array_values(array_unique(array_map(fn ($slug) => $moved[$slug] ?? $slug, $slugs)));
    }
}
