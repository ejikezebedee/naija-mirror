<?php

namespace App\Services\Content;

use App\Models\Article;
use App\Models\DataChart;
use App\Models\Media;
use App\Models\Video;
use App\Services\Content\AlsoRead\AlsoRead;
use App\Services\Content\AlsoRead\AlsoReadBlock;
use App\Services\Content\AlsoRead\AlsoReadRenderer;
use App\Services\ContentCache;
use App\Services\Data\ChartRenderer;
use App\Services\Media\VideoRenderer;
use App\Services\Newsroom\TextChecks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Block\Paragraph;

/**
 * Converts the newsroom's structured text (a CommonMark subset) into safe HTML.
 *
 * Safety model:
 *  - raw HTML in the source is escaped, never passed through (html_input = escape);
 *  - javascript:, data: and other unsafe link schemes are removed (allow_unsafe_links = false);
 *  - images may only reference approved library media ("media:123"); anything else is dropped;
 *  - headings are clamped to h2–h4 because the page owns the single h1.
 */
class ContentRenderer
{
    public function __construct(private readonly ContentCache $cache, private readonly ChartRenderer $charts, private readonly VideoRenderer $videos) {}

    /** The article body for readers, without the old fixed AI sentence (TextChecks::withoutAiNote; stored text unchanged). */
    /**
     * $alsoRead: automatic links to related stories (App\Services\Seo\RelatedStories), placed between paragraphs by
     * AlsoRead::insert; those the story has no room for are left out.
     *
     * @param  list<array{url: string, title: string}>  $alsoRead
     */
    public function renderArticle(Article $article, array $alsoRead = []): string
    {
        $body = TextChecks::withoutAiNote((string) $article->body);
        if ($article->body_format !== 'markdown') {
            $paragraphs = collect(preg_split('/\R\s*\R/u', trim($body), -1, PREG_SPLIT_NO_EMPTY) ?: [])
                ->map(fn (string $p) => '<p>'.e($p).'</p>')->values()->all();

            return implode("\n", AlsoRead::insertHtml($paragraphs, $alsoRead));
        }

        $paid = $article->kind === \App\Enums\ArticleKind::Sponsored || $article->affiliate_links;
        $key = 'article-html:n2:'.$article->id.':'.$article->revision.':'.($paid ? 'paid:' : '')
            .($alsoRead === [] ? '' : 'also:'.sha1((string) json_encode($alsoRead)).':').$this->cache->version();

        return Cache::remember($key, now()->addHours(6), fn () => $this->render($body, $paid, $alsoRead, $article->kind === \App\Enums\ArticleKind::Sponsored));
    }

    /**
     * @param  bool  $paidLinks  mark external links as paid: rel="sponsored nofollow" (sponsored content, affiliate links)
     * @param  list<array{url: string, title: string}>  $alsoRead  automatic "Also read:" links (renderArticle)
     * @param  bool  $paidPost  somebody paid for this text: a photo for news only is left out
     */
    public function render(string $markdown, bool $paidLinks = false, array $alsoRead = [], bool $paidPost = false): string
    {
        $media = $this->resolveMedia($markdown)->filter(fn (Media $m) => ! $paidPost || Media::forSaleOnly($m) !== null);

        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 12,
            'max_delimiters_per_line' => 500,
            'external_link' => [
                'internal_hosts' => [parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost'],
                'open_in_new_window' => false,
                'nofollow' => $paidLinks ? 'external' : '',
                'noopener' => 'external',
                'noreferrer' => 'external',
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new ExternalLinkExtension);
        $environment->addRenderer(Heading::class, new Renderers\ClampedHeadingRenderer, 10);
        $environment->addRenderer(Image::class, new Renderers\MediaImageRenderer($media), 10);
        $environment->addRenderer(Paragraph::class, new Renderers\FigureParagraphRenderer($media, $this->resolveCharts($markdown) + $this->resolveVideos($markdown)), 10);
        if ($alsoRead !== []) {
            $environment->addRenderer(AlsoReadBlock::class, new AlsoReadRenderer);
            $environment->addEventListener(DocumentParsedEvent::class, fn (DocumentParsedEvent $event) => AlsoRead::insert($event->getDocument(), $alsoRead));
        }

        $html = trim((new MarkdownConverter($environment))->convert($markdown)->getContent());

        // Only external links get "nofollow", and only when paid, so this marks exactly the paid links as rel="sponsored"
        // (Google's attribute for paid links), keeping nofollow for other search engines.
        return $paidLinks ? str_replace('rel="nofollow ', 'rel="sponsored nofollow ', $html) : $html;
    }

    /** Plain text for search, word counts and meta descriptions. */
    public function plainText(string $markdown): string
    {
        $text = preg_replace('/^\s*\[(chart|video):\d+\]\s*$/mu', ' ', $markdown) ?? '';
        $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $text) ?? '';
        $text = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? '';
        $text = preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]|\d+[.)])\s+/mu', '', $text) ?? '';
        $text = str_replace(['**', '__', '`'], '', $text);

        return trim(preg_replace('/[ \t]+/u', ' ', $text) ?? '');
    }

    /** @return list<int> media ids referenced as media:ID */
    public static function referencedMediaIds(string $markdown): array
    {
        preg_match_all('/\(media:(\d+)/', $markdown, $matches);

        return array_values(array_unique(array_map('intval', $matches[1])));
    }

    /** @return list<int> chart ids mentioned as "[chart:ID]" (in a paragraph, list item or quote of its own) */
    public static function referencedChartIds(string $markdown): array
    {
        preg_match_all('/\[chart:(\d{1,9})\]/', $markdown, $matches);

        return array_values(array_unique(array_map('intval', $matches[1])));
    }

    /** @return list<int> video ids mentioned as "[video:ID]" */
    public static function referencedVideoIds(string $markdown): array
    {
        preg_match_all('/\[video:(\d{1,9})\]/', $markdown, $matches);

        return array_values(array_unique(array_map('intval', $matches[1])));
    }

    /** @return array<string, string> approved, captioned, converted videos, rendered, keyed "video:ID" */
    private function resolveVideos(string $markdown): array
    {
        $ids = self::referencedVideoIds($markdown);
        if ($ids === []) {
            return [];
        }

        return Video::query()->with('captions')->whereIn('id', $ids)->where('status', 'ready')->whereNotNull('approved_at')->get()
            ->filter(fn (Video $video) => $video->embeddable())
            ->mapWithKeys(fn (Video $video) => ['video:'.$video->id => $this->videos->render($video)])->all();
    }

    /** @return array<string, string> charts of published datasets, rendered, keyed "chart:ID" */
    private function resolveCharts(string $markdown): array
    {
        $ids = self::referencedChartIds($markdown);
        if ($ids === []) {
            return [];
        }

        return DataChart::query()->with('dataset')->whereIn('id', $ids)
            ->whereHas('dataset', fn ($q) => $q->where('status', 'published'))->get()
            ->mapWithKeys(fn (DataChart $chart) => ['chart:'.$chart->id => $this->charts->render($chart)])->all();
    }

    /** @return Collection<int, Media> approved media keyed by id */
    private function resolveMedia(string $markdown): Collection
    {
        $ids = self::referencedMediaIds($markdown);

        return $ids === [] ? collect() : Media::query()->whereIn('id', $ids)->where('status', Media::APPROVED)->get()->keyBy('id');
    }
}
