<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Media;
use App\Models\Setting;
use App\Services\Newsroom\ReaderText;
use App\Support\Members;
use App\Support\Podcast;

/**
 * schema.org structured data that mirrors what is visible on the page (Google's
 * guidance: markup must describe visible content). Returned as arrays; the view
 * JSON-encodes them with HTML-safe flags.
 */
class SchemaBuilder
{
    /** Google's minimum for an Article image: width times height. */
    public const MIN_IMAGE_PIXELS = 50000;

    private ?MovementUrlGuard $guard = null;

    /** MV-10: every address put into structured data from typed values passes this guard (MovementUrlGuard). */
    private function guard(): MovementUrlGuard
    {
        return $this->guard ??= app(MovementUrlGuard::class);
    }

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
        $sameAs = $this->guard()->filter(preg_split('/\R/', (string) Setting::get('publisher.same_as', '')) ?: []);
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
            'isAccessibleForFree' => ! Members::locks($article),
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

        $video = $this->video($article);
        if ($video !== null) {
            $node['video'] = ['@id' => $video['@id']];
        }

        $graph = [$node, $this->breadcrumbs($article), $this->organization()];
        if ($video !== null) {
            $graph[] = $video;
        }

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
                    // Both MV-10 checks: the story's own (ReaderText::mayLink) and the site's (MovementUrlGuard).
                    'appearance' => $check->claim_url && $reader->mayLink($check->claim_url) && $this->guard()->allows($check->claim_url) ? ['@type' => 'CreativeWork', 'url' => $check->claim_url] : null,
                ]),
            ]);
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /**
     * The story's featured video (YouTube or TikTok) as a VideoObject, only when every value Google requires is real:
     * the name (the headline the player is shown under), a thumbnail (the story's own lead photo, which the player shows
     * as its poster; never an address on the platform, so the page names no third-party image), and the upload date.
     * The lead photo counts as the video's thumbnail only when it is the still copied from this video ("Post a video"
     * records the video's address as the image's source); any other photo would describe a different picture.
     * No `url`: it is not one of Google's VideoObject properties, and the platform's page is not where it plays here.
     * TikTok ids carry the time the video was made (App\Support\TikTok::createdAt); YouTube links and YouTube's oEmbed
     * give no date, so a YouTube video is not described rather than given an invented date.
     *
     * @return array<string, mixed>|null
     */
    public function video(Article $article): ?array
    {
        $video = $article->featuredVideo();
        $uploaded = $video?->createdAt();
        $lead = $article->leadMedia;
        $thumbnail = $video !== null && $lead !== null && $lead->isPublic() && $lead->source_url === $video->url ? $lead->url() : null;
        if (Members::locks($article) || $video === null || $uploaded === null || $thumbnail === null || trim((string) $article->title) === '') {
            return null;
        }

        return array_filter([
            '@type' => 'VideoObject',
            '@id' => $article->url().'#video',
            'name' => $article->title,
            'description' => $article->seo_description ?: $article->excerpt,
            'thumbnailUrl' => [$thumbnail],
            'uploadDate' => $uploaded->format(DATE_ATOM),
            // MV-10: typed addresses pass the movement guard like every other address in structured data.
            'embedUrl' => $this->guard()->allows($video->embedUrl()) ? $video->embedUrl() : null,
        ], fn ($value) => $value !== null && $value !== '');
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
            'isAccessibleForFree' => ! Members::locks($article),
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
            'associatedMedia' => Members::locks($article) ? null : array_filter([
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

        return $this->breadcrumbList($items);
    }

    /**
     * @param  list<array{name: string, item: string}>  $items  from the home page to the page itself, as the page's
     *                                                          visible breadcrumb shows them
     */
    public function breadcrumbList(array $items): array
    {
        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn ($item, $i) => ['@type' => 'ListItem', 'position' => $i + 1] + $item, $items, array_keys($items)),
        ];
    }

    /**
     * A page about the publisher or for readers (About, editorial policy, privacy, corrections, contact): WebPage or
     * one of its kinds (AboutPage, ContactPage), part of the website, published by the publisher. dateModified only when
     * the page shows when its text was last changed.
     *
     * @param  list<array{name: string, item: string}>  $crumbs
     */
    public function webPage(string $type, string $url, string $name, ?string $description, array $crumbs = [], ?\DateTimeInterface $modified = null): array
    {
        $page = array_filter([
            '@type' => $type,
            '@id' => $url.'#webpage',
            'url' => $url,
            'name' => $name,
            'description' => $description ?: null,
            'inLanguage' => config('site.language'),
            'dateModified' => $modified?->format(DATE_ATOM),
            'isPartOf' => $this->websiteReference(),
            'publisher' => ['@id' => url('/').'#publisher'],
        ], fn ($value) => $value !== null);
        if ($crumbs !== []) {
            $page['breadcrumb'] = $this->breadcrumbList($crumbs);
        }

        return ['@context' => 'https://schema.org', '@graph' => [$page, $this->organization()]];
    }

    /**
     * A listing (section, topic, country, politics, all sections): CollectionPage whose main entity is the list of the
     * stories this page shows, in order, by their address only (nothing about a story that the story's own page does
     * not say). A story marked "Don't show in Google" (indexable false) is left out of the list, as it is left out of the
     * sitemaps and /feed-index.xml (the indexable() scope), though readers still see it on the page; positions stay
     * 1, 2, 3 ... without gaps.
     *
     * @param  list<array{name: string, item: string}>  $crumbs
     * @param  iterable<int, Article>  $articles
     */
    public function collectionPage(string $url, string $name, ?string $description, array $crumbs, iterable $articles = []): array
    {
        $page = $this->webPage('CollectionPage', $url, $name, $description, $crumbs)['@graph'][0];
        $items = [];
        foreach ($articles as $article) {
            if ($article->indexable !== true) {
                continue;
            }
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'url' => $article->url()];
        }
        if ($items !== []) {
            $page['mainEntity'] = ['@type' => 'ItemList', 'itemListElement' => $items, 'numberOfItems' => count($items)];
        }

        return ['@context' => 'https://schema.org', '@graph' => [$page, $this->organization()]];
    }

    /**
     * The podcast hub: the PodcastSeries (the same @id the episodes' partOfSeries names) on a CollectionPage, with the
     * feed podcast apps read. The page is $url, the hub's canonical address (/podcast?page=N on later pages, as every
     * listing); the series itself is always <site>/podcast#series, the one the episodes name.
     */
    public function podcastSeries(string $description, ?string $url = null): array
    {
        $graph = $this->webPage('CollectionPage', $url ?? route('podcast'), Podcast::title(), $description, [
            ['name' => 'Home', 'item' => route('home')], ['name' => Podcast::title(), 'item' => route('podcast')],
        ])['@graph'];
        $graph[0]['mainEntity'] = ['@id' => route('podcast').'#series'];
        array_splice($graph, 1, 0, [[
            '@type' => 'PodcastSeries',
            '@id' => route('podcast').'#series',
            'name' => Podcast::title(),
            'description' => $description,
            'url' => route('podcast'),
            'webFeed' => route('podcast.feed'),
            'inLanguage' => config('site.language'),
            'publisher' => ['@id' => url('/').'#publisher'],
        ]]);

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /**
     * A person's or a desk's profile links that may appear as sameAs (MV-10 guard).
     *
     * @param  iterable<mixed>  $urls
     * @return list<string>
     */
    public function sameAs(iterable $urls): array
    {
        return $this->guard()->filter($urls);
    }

    /** @return array<string, string> */
    private function websiteReference(): array
    {
        return ['@type' => 'WebSite', '@id' => url('/').'#website', 'url' => url('/'), 'name' => (string) config('app.name')];
    }

    /**
     * Multiple aspect ratios are recommended; we provide the largest derivatives available, and only those of at least
     * MIN_IMAGE_PIXELS (Google's Article structured data asks for images of at least 50,000 pixels, width times height).
     */
    private function images(Article $article): array
    {
        if ($article->leadMedia && $article->leadMedia->isPublic()) {
            return collect($article->leadMedia->variantsFor('jpeg'))
                ->filter(fn ($v) => (int) $v['width'] * (int) $v['height'] >= self::MIN_IMAGE_PIXELS)
                ->sortByDesc('width')->take(2)
                ->map(fn ($v) => ['@type' => 'ImageObject', 'url' => $article->leadMedia->url($v['width']), 'width' => $v['width'], 'height' => $v['height']])
                ->values()->all();
        }

        // A legacy illustration is a generic drawing, not a picture of the story: it is not offered as the story's image
        // (the site's branded share card is not either; it stays a link-preview fallback only, App\Support\ShareImage).
        return [];
    }
}
