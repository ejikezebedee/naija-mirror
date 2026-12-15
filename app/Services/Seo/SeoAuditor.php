<?php

namespace App\Services\Seo;

use App\Models\Article;
use App\Models\Category;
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

    public function __construct(private readonly ArticleSeoInspector $inspector) {}

    /** @return array{site: list<array{level:string,message:string}>, articles: Collection, scanned: int} */
    public function run(): array
    {
        $articles = Article::query()->visible()->with(['category', 'leadMedia', 'tags'])
            ->withCount(['sourceRecords'])
            ->latest('publish_at')->limit(self::LIMIT)->get();

        // Duplicates are counted across all public stories, as in the editor, not only the newest LIMIT listed here.
        ['titles' => $titleCounts, 'descriptions' => $descriptionCounts] = ArticleSeoInspector::duplicateCounts();
        $linkedSlugs = $this->internallyLinkedSlugs($articles);
        $visibleSlugs = $articles->pluck('slug')->flip()->all();

        $findings = $articles->map(function (Article $article) use ($titleCounts, $descriptionCounts, $linkedSlugs, $visibleSlugs) {
            $issues = $this->inspector->inspect($article, [
                'titleTaken' => ($titleCounts[ArticleSeoInspector::duplicateKey(ArticleSeoInspector::searchTitle($article))] ?? 0) > 1,
                'descriptionTaken' => ($descriptionCounts[ArticleSeoInspector::duplicateKey(ArticleSeoInspector::searchDescription($article))] ?? 0) > 1,
                'visibleSlugs' => $visibleSlugs,
            ]);
            if (! isset($linkedSlugs[$article->slug])) {
                $issues[] = ['info', 'No other story links here in its text (automatic links are not counted).'];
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
        return $this->inspector->outgoingSlugs($article);
    }
}
