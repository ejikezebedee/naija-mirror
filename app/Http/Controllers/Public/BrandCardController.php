<?php

namespace App\Http\Controllers\Public;

use App\Models\Category;
use Illuminate\Http\Response;

/**
 * GET /cards/{section}.svg: the section card shown in a story's image slot when the story has no photo and no
 * illustration (Article::imageUrl, owner 2026-12-12: "a lot of already published news has no cover image"). It is text
 * and the brand only and says plainly that there is no photograph. It has one dark palette that reads well on the light
 * and the dark site alike, like a photograph does: an image shown with <img> cannot see the site's Theme setting
 * (html[data-theme]), and prefers-color-scheme inside it would follow the device instead of the reader's choice on the
 * site (review finding). No script, no external resource; its own strict Content-Security-Policy.
 */
class BrandCardController
{
    public function __invoke(string $section): Response
    {
        $category = Category::query()->where('slug', $section)->first(['name', 'slug']);
        abort_if($category === null, 404);

        return response(self::svg((string) $category->name), 200, [
            'Content-Type' => 'image/svg+xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=86400',
            // Kept by ResponseHeaders for this route: only the card's own inline style may apply.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
        ]);
    }

    /** The card for a section name (escaped for XML; long names get a smaller type size). */
    public static function svg(string $section): string
    {
        $name = mb_strimwidth(trim($section) === '' ? 'News' : trim($section), 0, 34, '…');
        $length = mb_strlen($name);
        $size = $length <= 14 ? 72 : ($length <= 22 ? 54 : 40);
        $label = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $brand = htmlspecialchars((string) config('app.name', 'The Naija Mirror'), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="800" height="480" viewBox="0 0 800 480" role="img" aria-label="{$label}: no photograph for this story">
<style>
.bg{fill:#202620}.ink{fill:#eeeae1}.muted{fill:#b6b6a9}.accent{fill:#efa0a2}.rule{stroke:#efa0a2}.frame{fill:none;stroke:#42483e}
.serif{font-family:Georgia,'Times New Roman',serif}.sans{font-family:Arial,Helvetica,sans-serif}
</style>
<rect class="bg" width="800" height="480"/>
<rect class="frame" x="24" y="24" width="752" height="432" stroke-width="2"/>
<text class="accent sans" x="64" y="100" font-size="18" font-weight="700" letter-spacing="3">{$brand}</text>
<line class="rule" x1="64" y1="122" x2="176" y2="122" stroke-width="4"/>
<text class="ink serif" x="64" y="262" font-size="{$size}" font-weight="700">{$label}</text>
<text class="muted sans" x="64" y="404" font-size="18">No photograph is available for this story</text>
</svg>
SVG;
    }
}
