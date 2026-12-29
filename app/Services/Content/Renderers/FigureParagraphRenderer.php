<?php

namespace App\Services\Content\Renderers;

use App\Models\Media;
use App\Support\PhotoCredit;
use App\Support\YouTube;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use Illuminate\Support\Collection;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\Block\ParagraphRenderer;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * A paragraph containing only a library image becomes a <figure> with a caption
 * (from the image title or the media record) and a visible credit line. A paragraph
 * containing only "[chart:ID]" or "[video:ID]" becomes that chart or video (pre-rendered;
 * only published datasets and approved, captioned videos are present).
 */
final class FigureParagraphRenderer implements NodeRendererInterface
{
    /**
     * @param  Collection<int, Media>  $media
     * @param  array<string, string>  $embeds  "chart:ID" / "video:ID" => rendered HTML
     */
    public function __construct(private readonly Collection $media, private readonly array $embeds = []) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string|HtmlElement|\Stringable|null
    {
        Paragraph::assertInstanceOf($node);
        assert($node instanceof Paragraph);

        $embed = self::soleEmbed($node);
        if ($embed !== null) {
            // A chart or video that is missing or not cleared for readers renders nothing.
            return $this->embeds[$embed] ?? '';
        }

        $videoId = $this->soleYouTubeLink($node);
        if ($videoId !== null) {
            return (string) YouTube::placeholder($videoId, 'Video');
        }

        $image = $this->soleImage($node);
        if ($image === null) {
            return (new ParagraphRenderer)->render($node, $childRenderer);
        }

        $item = MediaImageRenderer::resolve($image, $this->media);
        if ($item === null) {
            return '';
        }

        $alt = trim(MediaImageRenderer::altText($image)) ?: (string) $item->alt;
        $caption = PhotoCredit::caption($item, $image->getTitle());
        $credit = (string) PhotoCredit::credit($item);

        $captionParts = [];
        if ($caption !== '') {
            $captionParts[] = e($caption);
        }
        if ($credit !== '') {
            $captionParts[] = new HtmlElement('span', ['class' => 'credit'], $credit);
        }

        $children = [MediaImageRenderer::picture($item, $alt)];
        if ($captionParts !== []) {
            $children[] = new HtmlElement('figcaption', [], implode(' ', array_map('strval', $captionParts)));
        }

        return new HtmlElement('figure', ['class' => 'body-figure'], $children);
    }

    /** A paragraph consisting only of a YouTube URL (as plain text or as a link) → the video id. */
    private function soleYouTubeLink(Paragraph $paragraph): ?string
    {
        $text = '';
        foreach ($paragraph->children() as $child) {
            if ($child instanceof Link) {
                $text .= $child->getUrl();
            } elseif ($child instanceof Text) {
                $text .= $child->getLiteral();
            } elseif (! $child instanceof Newline) {
                return null;
            }
        }
        $text = trim($text);

        return preg_match('#^https?://\S+$#i', $text) ? YouTube::id($text) : null;
    }

    /** A paragraph consisting only of "[chart:ID]" or "[video:ID]" → "chart:ID" / "video:ID". */
    private static function soleEmbed(Paragraph $paragraph): ?string
    {
        $text = '';
        foreach ($paragraph->children() as $child) {
            if ($child instanceof Text) {
                $text .= $child->getLiteral();
            } elseif (! $child instanceof Newline) {
                return null;
            }
        }

        return preg_match('/^\[(chart|video):(\d{1,9})\]$/', trim($text), $m) ? $m[1].':'.(int) $m[2] : null;
    }

    private function soleImage(Paragraph $paragraph): ?Image
    {
        $image = null;
        foreach ($paragraph->children() as $child) {
            if ($child instanceof Image && $image === null) {
                $image = $child;

                continue;
            }
            if (($child instanceof Text && trim($child->getLiteral()) === '') || $child instanceof Newline) {
                continue;
            }

            return null;
        }

        return $image;
    }
}
