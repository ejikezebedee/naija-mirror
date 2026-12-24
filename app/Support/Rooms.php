<?php

namespace App\Support;

use App\Enums\ProductType;
use App\Models\Article;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ContentCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The rooms beside the news: podcast, videos, shop and the YouTube channel. As with the podcast (App\Support\PodcastMenu),
 * the menus never lead to an empty room: a room's link appears with its first item. Kept with ContentCache, so the
 * checks cost no query per page and a change in the newsroom shows at once.
 */
final class Rooms
{
    /** Topics that get their own shelf in the video room, once a video story carries them. */
    public const SHELVES = ['documentaries' => 'Documentaries', 'interviews' => 'Interviews'];

    /** The switch in Publisher settings; the shop is on unless it was switched off. */
    public static function shopEnabled(): bool
    {
        return (bool) Setting::get('features.shop', true) && Tables::ready('products');
    }

    /** Asked by news pages, so a fault of the shop closes the shop here and never the page: it is reported and answered with no. */
    public static function shopOpen(): bool
    {
        return rescue(fn () => self::shopEnabled()
            && app(ContentCache::class)->remember('shop-has-products', fn () => Product::query()->where('published', true)->exists(), 60, 300), false);
    }

    /** @return Collection<int, Product> products on sale for a page that is not the shop's own; none when the shop has a fault */
    public static function products(?int $limit = null): Collection
    {
        return rescue(fn () => self::shopEnabled() ? Product::query()->onSale()->with('media')->when($limit, fn (Builder $q) => $q->limit($limit))->get() : new Collection, new Collection);
    }

    public static function videosOpen(): bool
    {
        return app(ContentCache::class)->remember('videos-has-stories', fn () => self::videos()->exists(), 60, 300);
    }

    /** @return Builder<Article> visible stories with a featured YouTube or TikTok video, newest first */
    public static function videos(): Builder
    {
        return Article::query()->visible()->whereNotNull('video_url')->where('video_url', '!=', '')
            ->with(['leadMedia', 'category.parent', 'author', 'audio'])
            ->orderByDesc('publish_at')->orderByDesc('id');
    }

    /**
     * What the Watch and Shop menus show besides their fixed links: the shelves and kinds that have something in them,
     * and the newest video and product with their pictures. Plain values only, so they can be kept.
     *
     * @return array{shelves: array<string, string>, video: ?array{title: string, url: string, image: ?string}, types: array<string, string>, product: ?array{title: string, url: string, image: ?string}}
     */
    public static function menu(): array
    {
        return app(ContentCache::class)->remember('room-menu:v1', function (): array {
            $video = self::videos()->first();
            $shelves = $video === null ? [] : array_filter(self::SHELVES,
                fn (string $title, string $slug) => self::videos()->whereHas('tags', fn ($q) => $q->where('tags.slug', $slug))->exists(), ARRAY_FILTER_USE_BOTH);
            $products = self::products();
            $product = $products->first();
            $types = [];
            foreach (ProductType::cases() as $type) {
                if ($products->contains('type', $type)) {
                    $types[$type->value] = $type->label();
                }
            }

            return [
                'shelves' => $shelves,
                'video' => $video === null ? null : ['title' => $video->title, 'url' => $video->url(), 'image' => $video->imageUrl(480)],
                'types' => $types,
                'product' => $product === null ? null : ['title' => $product->name, 'url' => $product->url(),
                    'image' => $product->media?->isPublic() ? $product->media->url(480) : null],
            ];
        }, 60, 300);
    }

    /** The channel page from Publisher settings, or null (then no button is shown). */
    public static function youtubeChannel(): ?string
    {
        $url = Setting::get('social.youtube_url');

        return is_string($url) && self::isChannel($url) ? $url : null;
    }

    /** The channel address that opens YouTube's own "Subscribe?" question. */
    public static function youtubeSubscribeUrl(): ?string
    {
        $url = self::youtubeChannel();

        return $url === null ? null : rtrim($url, '/').'?sub_confirmation=1';
    }

    public static function isChannel(string $url): bool
    {
        return preg_match('~^https://(www\.|m\.)?youtube\.com/(@[\p{L}\p{N}._-]{1,60}|channel/[A-Za-z0-9_-]{10,40}|c/[\p{L}\p{N}._-]{1,100}|user/[A-Za-z0-9._-]{1,100})/?$~u', $url) === 1;
    }

    /**
     * The weekly shows, from Publisher settings: one per line, "Day | Show | What it is".
     *
     * @return list<array{day: string, show: string, about: string}>
     */
    public static function schedule(): array
    {
        $shows = [];
        foreach (preg_split('/\R/', (string) Setting::get('show.schedule', '')) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line, 3));
            if (count($parts) >= 2 && $parts[0] !== '' && $parts[1] !== '') {
                $shows[] = ['day' => $parts[0], 'show' => $parts[1], 'about' => $parts[2] ?? ''];
            }
        }

        return array_slice($shows, 0, 7);
    }

    public static function aboutPhoto(): ?Media
    {
        $id = Setting::get('about.photo_media_id');
        $media = $id ? Media::query()->find($id) : null;

        return $media?->isPublic() ? $media : null;
    }
}
