<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Media;
use Illuminate\Support\Facades\Storage;

/**
 * The picture a link preview shows (Facebook, WhatsApp, X, LinkedIn, Telegram ...), with the size and type tags
 * that let a platform show it on the very first share.
 *
 * A story uses its own picture (storyImageUrl below), asked for at 1200 pixels wide (the media pipeline already
 * makes a 1200 derivative when the original is at least that wide; otherwise the largest one is used).
 *
 * A photo with a point that must stay in view (Media::focus) has a file of its own, 1200x630: around that point,
 * or, for an upright photo, the whole of it on midnight blue.
 *
 * A photo above MAX_BYTES gives way to its next smaller copy.
 *
 * A story without a picture, or with only an SVG drawing (link previews cannot show SVG), shares its headline card
 * (ShareCard: headline, section and logo, 1200x630), so that two such stories do not look the same in a chat. Its alt
 * text says that it is a text card. It is for link previews only: structured data, sitemaps and feeds use
 * storyImageUrl or the media itself, and Article::imageUrl()'s section card (/cards/<section>.svg) is never offered
 * here. A story that may not have a card (ShareCard::allowedFor) and every other page share the site's branded card
 * (public/brand/og-default.jpg, 1200x630).
 */
final class ShareImage
{
    private const RASTER_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];

    /** Many chat apps leave out a preview picture above about 300 KB. */
    public const MAX_BYTES = 300_000;

    public const DEFAULT_PATH = 'brand/og-default.jpg';

    public function __construct(
        public readonly string $url,
        public readonly ?int $width,
        public readonly ?int $height,
        public readonly ?string $type,
        public readonly string $alt,
    ) {}

    /** The site's branded card: logo on the house background, 1200x630. */
    public static function default(): self
    {
        return new self(asset(self::DEFAULT_PATH), 1200, 630, 'image/jpeg', config('app.name').' logo');
    }

    /** @param  bool  $light  for a link preview: a heavy photo gives way to a smaller copy (feeds need the full width) */
    public static function forArticle(Article $article, bool $light = true): self
    {
        $url = ($light ? self::cutPhotoUrl($article) ?? self::lightPhotoUrl($article) : null) ?? self::storyImageUrl($article);
        $type = $url === null ? null : self::rasterType($url);
        if ($url === null || $type === null) {
            return self::headlineCard($article) ?? self::default();
        }

        [$width, $height] = self::sizeFromMedia($article, $url) ?? self::sizeFromPublicFile($url) ?? [null, null];
        $alt = trim($article->imageAlt());

        return new self($url, $width, $height, $type, $alt !== '' ? $alt : (string) $article->title);
    }

    /** The headline card of a published story that has no picture to share, or null when it may not have one. */
    private static function headlineCard(Article $article): ?self
    {
        $url = ShareCard::url($article);

        return $url === null ? null : new self($url, ShareCard::WIDTH, ShareCard::HEIGHT, 'image/jpeg',
            config('app.name').' text card (no photograph): '.ShareCard::headline($article));
    }

    /** The cut-out around the point that must stay in view (MediaIngestor), for a photo that has one. */
    private static function cutPhotoUrl(Article $article): ?string
    {
        $media = $article->leadMedia;
        $cut = $media?->isPublic() === true ? $media->variantsFor(Media::SHARE)[0] ?? null : null;

        return $cut === null ? null : Storage::disk('public')->url($cut['path']);
    }

    /** The largest copy of the story's photo, up to 1200 wide, that a chat app still shows; null when that cannot be told. */
    private static function lightPhotoUrl(Article $article): ?string
    {
        $media = $article->leadMedia;
        if ($media === null || ! $media->isPublic()) {
            return null;
        }
        $disk = Storage::disk('public');
        foreach ([1200, 800, 480] as $width) {
            $url = $media->url($width);
            $path = collect($media->variantsFor('jpeg'))->pluck('path')->first(fn (string $path) => $disk->url($path) === $url);
            if ($path === null || ! $disk->exists($path)) {
                return null;
            }
            if ($disk->size($path) <= self::MAX_BYTES) {
                return $url;
            }
        }

        return null;
    }

    /** The story's own picture at 1200 wide (never its section card: Article::ownImageUrl). */
    public static function storyImageUrl(Article $article): ?string
    {
        $url = $article->ownImageUrl(1200);

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function isSecure(): bool
    {
        return str_starts_with($this->url, 'https://');
    }

    /** MIME type for a raster image address, or null (SVG, unknown or no extension). */
    public static function rasterType(string $url): ?string
    {
        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return self::RASTER_TYPES[$extension] ?? null;
    }

    /** Exact size of the media derivative behind this address (stored when the derivative was made). */
    private static function sizeFromMedia(Article $article, string $url): ?array
    {
        $media = $article->leadMedia;
        if ($media === null || ! $media->isPublic()) {
            return null;
        }
        foreach ($media->variants ?? [] as $variant) {
            if (Storage::disk('public')->url($variant['path']) === $url) {
                return [(int) $variant['width'], (int) $variant['height']];
            }
        }

        return null;
    }

    /** Size read from a file of this site's own public folder (brand images, a future fallback card). */
    private static function sizeFromPublicFile(string $url): ?array
    {
        $base = rtrim(asset(''), '/').'/';
        if (! str_starts_with($url, $base)) {
            return null;
        }
        $relative = rawurldecode((string) parse_url(substr($url, strlen($base)), PHP_URL_PATH));
        if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0")) {
            return null;
        }
        $file = public_path($relative);
        $size = is_file($file) ? @getimagesize($file) : false;

        return $size ? [(int) $size[0], (int) $size[1]] : null;
    }
}
