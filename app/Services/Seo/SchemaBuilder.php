<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Media;
use App\Models\Setting;
use App\Services\Newsroom\ReaderText;
use App\Support\Podcast;

/**
 * schema.org structured data that mirrors what is visible on the page (Google's
 * guidance: markup must describe visible content). Returned as arrays; the view
 * JSON-encodes them with HTML-safe flags.
 */
class SchemaBuilder
{
    public function organization(): array
    {
        $org = [
            '@type' => 'NewsMediaOrganization',
            '@id' => url('/').'#publisher',
            'name' => config('app.name'),
            'url' => url('/'),
        ];
        if ($legal = Setting::get('publisher.legal_name')) {
            $org['legalName'] = $legal;
        }
        $logoId = Setting::get('publisher.logo_media_id');
        if ($logoId && ($logo = Media::query()->find($logoId)) && $logo->isPublic()) {
            $org['logo'] = ['@type' => 'ImageObject', 'url' => $logo->url(600), 'width' => min(600, $logo->width), 'height' => $logo->heightFor(min(600, $logo->width))];
        } else {
            // The official logo shipped with the site (public/brand, generated from resources/brand).
            $org['logo'] = ['@type' => 'ImageObject', 'url' => asset('brand/logo.png'), 'width' => 960, 'height' => 276];
        }
        $sameAs = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) Setting::get('publisher.same_as', '')) ?: []), fn ($u) => filter_var($u, FILTER_VALIDATE_URL)));
        if ($sameAs !== []) {
            $org['sameAs'] = $sameAs;
        }
        foreach (['publishingPrinciples' => 'policy', 'correctionsPolicy' => 'corrections', 'masthead' => 'about'] as $property => $route) {
            $org[$property] = route($route);
        }
        if ($email = Setting::get('contact.editorial_email')) {
            $org['contactPoint'] = ['@type' => 'ContactPoint', 'contactType' => 'editorial', 'email' => $email];
        }

        return $org;
    }

    public function website(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'WebSite', '@id' => url('/').'#website', 'url' => url('/'), 'name' => config('app.name'), 'inLanguage' => config('site.language'), 'publisher' => ['@id' => url('/').'#publisher']],
                $this->organization(),
            ],
        ];
    }

    public function article(Article $article): array
    {
        if ($article->kind === ArticleKind::Podcast && $article->audio !== null) {
            return $this->podcastEpisode($article);
        }

        $type = match ($article->kind) {
            ArticleKind::News, ArticleKind::FactCheck => 'NewsArticle',
            ArticleKind::Opinion => 'OpinionNewsArticle',
            ArticleKind::Analysis => 'AnalysisNewsArticle',
            ArticleKind::Explainer => 'BackgroundNewsArticle',
            ArticleKind::Live => 'LiveBlogPosting',
            ArticleKind::Sponsored => 'AdvertiserContentArticle',
            // An episode without audio (not publishable, but possible in previews) is described as an article.
            ArticleKind::Podcast => 'Article',
        };

        $published = $article->first_published_at ?? $article->publish_at;
        $modified = $article->content_updated_at && $article->content_updated_at->gt($published) ? $article->content_updated_at : $published;

        $node = [
            '@type' => $type,
            '@id' => $article->url().'#article',
            'mainEntityOfPage' => $article->url(),
            // The whole headline, as the page's H1 shows it (Google no longer limits it to 110 characters; a cut one
            // would no longer match the visible title).
            'headline' => $article->title,
            'description' => $article->seo_description ?: $article->excerpt,
            'datePublished' => $published->toAtomString(),
            'dateModified' => $modified->toAtomString(),
            'inLanguage' => config('site.language'),
            'articleSection' => $article->category->name,
            // Paid content is credited to its sponsor as an Organization, never to a journalist as a Person.
            'author' => [$article->isSponsored() ? ['@type' => 'Organization', 'name' => (string) $article->sponsor] : $this->author($article->author)],
            'publisher' => ['@id' => url('/').'#publisher'],
            'isAccessibleForFree' => true,
        ];
        if ($article->word_count > 0) {
            $node['wordCount'] = $article->word_count;
        }
        if ($article->tags->isNotEmpty()) {
            $node['keywords'] = $article->tags->pluck('name')->implode(', ');
        }
        if ($image = $this->images($article)) {
            $node['image'] = $image;
        }

        // Live updates and a fact check's verdict carry the cuts the page makes (ReaderText: never a movement website's
        // address, nor the page of a source readers see unlinked; follow-up review of PR 62, items 1 and 2).
        $reader = ReaderText::forSources($article->sourceRecords);
        if ($article->kind === ArticleKind::Live) {
            $node['coverageStartTime'] = $published->toAtomString();
            if ($article->live_ended_at) {
                $node['coverageEndTime'] = $article->live_ended_at->toAtomString();
            }
            $node['liveBlogUpdate'] = $article->liveUpdates->take(50)->map(fn ($u) => [
                '@type' => 'BlogPosting',
                'headline' => mb_substr($u->headline ? $reader->note($u->headline, ReaderText::WITHHELD_HEADLINE) : trim(ReaderText::visibleText($reader->liveUpdateHtml($u->body))), 0, 110),
                'datePublished' => $u->posted_at->toAtomString(),
                'url' => $article->url().'#update-'.$u->id,
            ])->values()->all();
        }

        $graph = [$node, $this->breadcrumbs($article), $this->organization()];

        $check = $article->factCheck;
        // A claim withheld in full leaves the ClaimReview out (it has nothing to review); a withheld claimant leaves out
        // the claim's author (follow-up review of PR 62, N1).
        $claim = $check ? $reader->note($check->claim) : '';
        $claimant = $check ? $reader->note($check->claimant) : '';
        if ($article->kind === ArticleKind::FactCheck && $check && $check->isSignedOff() && $claim !== ReaderText::WITHHELD_NOTE) {
            $rating = ['@type' => 'Rating', 'alternateName' => $check->rating->label()];
            if ($check->rating->scale() !== null) {
                $rating += ['ratingValue' => $check->rating->scale(), 'bestRating' => 5, 'worstRating' => 1];
            }
            $graph[] = array_filter([
                '@type' => 'ClaimReview',
                'url' => $article->url(),
                'claimReviewed' => $claim,
                'datePublished' => $published->toDateString(),
                'author' => ['@id' => url('/').'#publisher'],
                'reviewRating' => $rating,
                'itemReviewed' => array_filter([
                    '@type' => 'Claim',
                    'author' => $claimant !== ReaderText::WITHHELD_NOTE ? ['@type' => 'Thing', 'name' => $claimant] : null,
                    'datePublished' => $check->claim_date?->toDateString(),
                    'appearance' => $reader->mayLink($check->claim_url) ? ['@type' => 'CreativeWork', 'url' => $check->claim_url] : null,
                ]),
            ]);
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /**
     * A podcast episode page: PodcastEpisode with the audio as associatedMedia (AudioObject), part of the
     * PodcastSeries whose feed is /podcast/feed.xml. Only what the page shows: title, summary, date, duration,
     * episode and season numbers, cover.
     */
    public function podcastEpisode(Article $article): array
    {
        $audio = $article->audio;
        $published = $article->first_published_at ?? $article->publish_at;
        $modified = $article->content_updated_at && $article->content_updated_at->gt($published) ? $article->content_updated_at : $published;

        $node = array_filter([
            '@type' => 'PodcastEpisode',
            '@id' => $article->url().'#episode',
            'url' => $article->url(),
            'mainEntityOfPage' => $article->url(),
            'name' => $article->title,
            'headline' => $article->title,
            'description' => $article->seo_description ?: $article->excerpt,
            'datePublished' => $published->toAtomString(),
            'dateModified' => $modified->toAtomString(),
            'inLanguage' => config('site.language'),
            'episodeNumber' => $article->episode_number,
            'timeRequired' => $audio->isoDuration(),
            'author' => [$this->author($article->author)],
            'publisher' => ['@id' => url('/').'#publisher'],
            'isAccessibleForFree' => true,
            'image' => $this->images($article) ?: null,
            'keywords' => $article->tags->isNotEmpty() ? $article->tags->pluck('name')->implode(', ') : null,
            'partOfSeason' => $article->season_number ? ['@type' => 'PodcastSeason', 'seasonNumber' => $article->season_number] : null,
            'partOfSeries' => [
                '@type' => 'PodcastSeries',
                '@id' => route('podcast').'#series',
                'name' => Podcast::title(),
                'url' => route('podcast'),
                'webFeed' => route('podcast.feed'),
            ],
            'associatedMedia' => array_filter([
                '@type' => 'AudioObject',
                'contentUrl' => $audio->url(),
                'encodingFormat' => $audio->mime,
                'duration' => $audio->isoDuration(),
                'contentSize' => $audio->size.' B',
            ]),
        ], fn ($value) => $value !== null);

        return ['@context' => 'https://schema.org', '@graph' => [$node, $this->breadcrumbs($article), $this->organization()]];
    }

    /**
     * The byline as schema.org: its public profile (one desk, one profile: User::publicProfile). A newsroom desk is an
     * Organization that is part of the publisher, never a Person; a journalist is a Person with their profile page.
     *
     * @return array<string, mixed>
     */
    public function author(\App\Models\User $user): array
    {
        $profile = $user->publicProfile();
        if ($profile->is_system) {
            return ['@type' => 'Organization', 'name' => $profile->name, 'url' => $profile->publicUrl(), 'parentOrganization' => ['@id' => url('/').'#publisher']];
        }

        return ['@type' => 'Person', 'name' => $profile->name, 'url' => $profile->publicUrl()] + ($profile->job_title ? ['jobTitle' => $profile->job_title] : []);
    }

    public function breadcrumbs(Article $article): array
    {
        $items = [['name' => 'Home', 'item' => route('home')]];
        $category = $article->category;
        if ($category->parent) {
            $items[] = ['name' => $category->parent->name, 'item' => $category->parent->url()];
        }
        $items[] = ['name' => $category->name, 'item' => $category->url()];
        $items[] = ['name' => $article->title, 'item' => $article->url()];

        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn ($item, $i) => ['@type' => 'ListItem', 'position' => $i + 1] + $item, $items, array_keys($items)),
        ];
    }

    /** Multiple aspect ratios are recommended; we provide the largest derivatives available. */
    private function images(Article $article): array
    {
        if ($article->leadMedia && $article->leadMedia->isPublic()) {
            return collect($article->leadMedia->variantsFor('jpeg'))->sortByDesc('width')->take(2)
                ->map(fn ($v) => ['@type' => 'ImageObject', 'url' => $article->leadMedia->url($v['width']), 'width' => $v['width'], 'height' => $v['height']])
                ->values()->all();
        }

        // A legacy illustration is a generic drawing, not a picture of the story: it is not offered as the story's image
        // (the site's branded share card is not either; it stays a link-preview fallback only, App\Support\ShareImage).
        return [];
    }
}
