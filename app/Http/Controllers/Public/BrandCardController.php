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

        // The band of the cap in the masthead, as under the site's header (public/assets/network.css).
        $stripes = '<rect class="ink" y="450" width="800" height="30"/>';
        for ($x = 0; $x < 800; $x += 100) {
            $stripes .= '<rect class="red" x="'.$x.'" y="450" width="52" height="30"/><rect class="black" x="'.($x + 64).'" y="450" width="24" height="30"/>';
        }

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="800" height="480" viewBox="0 0 800 480" role="img" aria-label="{$label}: no photograph for this story">
<style>
.bg{fill:#0a3d20}.ink{fill:#fff}.muted{fill:#c5d6c9}.red{fill:#b3121d}.black{fill:#16130f}
.sans{font-family:Arial,Helvetica,sans-serif}
</style>
<rect class="bg" width="800" height="480"/>
<text class="ink sans" x="56" y="92" font-size="26" font-weight="700">{$brand}</text>
<text class="ink sans" x="56" y="270" font-size="{$size}" font-weight="700" letter-spacing="-1">{$label}</text>
<text class="muted sans" x="56" y="400" font-size="20">No photograph is available for this story</text>
{$stripes}
</svg>
SVG;
    }
}
