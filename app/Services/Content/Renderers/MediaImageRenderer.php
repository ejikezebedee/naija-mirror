<?php

namespace App\Services\Content\Renderers;

use App\Models\Media;
use Illuminate\Support\Collection;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * Renders ![alt](media:ID "caption") as a responsive <picture>. Images pointing
 * anywhere else, or at media that is not approved, render nothing.
 */
final class MediaImageRenderer implements NodeRendererInterface
{
    /** @param Collection<int, Media> $media */
    public function __construct(private readonly Collection $media) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string|HtmlElement
    {
        Image::assertInstanceOf($node);

        $item = self::resolve($node, $this->media);
        if ($item === null) {
            return '';
        }

        $alt = trim(self::altText($node)) ?: (string) $item->alt;

        return self::picture($item, $alt);
    }

    public static function resolve(Image $node, Collection $media): ?Media
    {
        if (! preg_match('/^media:(\d+)$/', $node->getUrl(), $m)) {
            return null;
        }
        $item = $media->get((int) $m[1]);

        return $item instanceof Media && $item->isPublic() ? $item : null;
    }

    public static function altText(Node $node): string
    {
        $text = '';
        foreach ($node->iterator() as $child) {
            if ($child instanceof Text || $child instanceof Code) {
                $text .= $child->getLiteral();
            }
        }

        return $text;
    }

    /**
     * @param  bool  $priority  fetchpriority="high": only for the page's largest first-screen image (its LCP element),
     *                          never together with $lazy
     */
    public static function picture(Media $item, string $alt, string $sizes = '(min-width: 900px) 760px, 100vw', bool $lazy = true, bool $priority = false, ?int $maxWidth = null): HtmlElement
    {
        $sources = [];
        foreach (['avif' => 'image/avif', 'webp' => 'image/webp'] as $format => $type) {
            $srcset = $item->srcset($format, $maxWidth);
            if ($srcset !== '') {
                $sources[] = new HtmlElement('source', ['type' => $type, 'srcset' => $srcset, 'sizes' => $sizes], '', true);
            }
        }

        $width = min(1200, $maxWidth ?? 1200, $item->width);
        $attributes = [
            'src' => (string) $item->url($width),
            'srcset' => $item->srcset('jpeg', $maxWidth),
            'sizes' => $sizes,
            'width' => (string) $width,
            'height' => (string) $item->heightFor($width),
            'alt' => $alt,
            'loading' => $lazy ? 'lazy' : 'eager',
            'decoding' => 'async',
        ];
        if (($classes = $item->focusClasses()) !== null) {
            $attributes['class'] = $classes;
        }
        if ($priority && ! $lazy) {
            $attributes['fetchpriority'] = 'high';
        }
        $img = new HtmlElement('img', $attributes, '', true);

        return new HtmlElement('picture', [], array_merge($sources, [$img]));
    }
}
