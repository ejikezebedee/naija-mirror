<?php

namespace App\Support;

use App\Models\Article;
use Illuminate\Support\Facades\Storage;

/**
 * The picture a link preview shows (Facebook, WhatsApp, X, LinkedIn, Telegram ...), with the size and type tags
 * that let a platform show it on the very first share.
 *
 * A story uses its own picture (storyImageUrl below), asked for at 1200 pixels wide (the media pipeline already
 * makes a 1200 derivative when the original is at least that wide; otherwise the largest one is used). Link
 * previews cannot show SVG drawings, so anything that is not a JPEG, PNG, WebP or GIF falls back to the site's
 * branded card (public/brand/og-default.jpg, 1200x630), and so does a story without a picture.
 *
 * Branch feature/newsroom-covers splits Article::imageUrl() into ownImageUrl() (the story's own picture) and a
 * section card (/cards/<section>.svg) for stories without one, and rules that social metadata uses only
 * ownImageUrl(), so the section card is never offered as the story's picture. storyImageUrl() already follows
 * that rule: it asks for ownImageUrl() when the model has it. A story without a photo then shares the site's
 * branded card, not the section card (which is an SVG and could not be shown anyway).
 */
final class ShareImage
{
    private const RASTER_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];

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

    public static function forArticle(Article $article): self
    {
        $url = self::storyImageUrl($article);
        $type = $url === null ? null : self::rasterType($url);
        if ($url === null || $type === null) {
            return self::default();
        }

        [$width, $height] = self::sizeFromMedia($article, $url) ?? self::sizeFromPublicFile($url) ?? [null, null];
        $alt = trim($article->imageAlt());

        return new self($url, $width, $height, $type, $alt !== '' ? $alt : (string) $article->title);
    }

    /**
     * The story's own picture at 1200 wide. Article::ownImageUrl() comes with branch feature/newsroom-covers; until
     * then imageUrl() is the story's own picture. Once that branch is merged this can call ownImageUrl() directly.
     */
    public static function storyImageUrl(Article $article): ?string
    {
        $method = method_exists($article, 'ownImageUrl') ? 'ownImageUrl' : 'imageUrl';
        $url = $article->{$method}(1200);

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
