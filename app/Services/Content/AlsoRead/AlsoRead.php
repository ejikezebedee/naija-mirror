<?php

namespace App\Services\Content\AlsoRead;

use App\Models\Article;
use App\Services\Newsroom\TextChecks;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Where automatic "Also read:" links go inside a story (register item ENG-08): after every EVERY-th paragraph of the
 * story's own text (top-level paragraphs only, never inside a list or a quote), and never after the last one, so a
 * link always sits between two paragraphs of the story. A short story has room for fewer links, or none.
 */
final class AlsoRead
{
    /** One link after paragraphs 3, 6, ... */
    public const EVERY = 3;

    /**
     * The story's top-level paragraphs, counted on the text readers get (TextChecks::withoutAiNote), the same way the
     * renderer places the links.
     */
    public static function paragraphs(Article $article): int
    {
        $body = TextChecks::withoutAiNote((string) $article->body);
        if ($article->body_format !== 'markdown') {
            return count(preg_split('/\R\s*\R/u', trim($body), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        }
        $environment = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 12]);
        $environment->addExtension(new CommonMarkCoreExtension);

        return count(self::topLevel((new MarkdownParser($environment))->parse($body)));
    }

    /** How many links a story of $paragraphs paragraphs has room for, at most $max. */
    public static function slots(int $paragraphs, int $max): int
    {
        $slots = 0;
        while ($slots < $max && self::EVERY * ($slots + 1) < $paragraphs) {
            $slots++;
        }

        return $slots;
    }

    /**
     * Adds the links to a parsed story, each after its paragraph; links beyond the room the story has are dropped.
     *
     * @param  list<array{url: string, title: string}>  $links
     */
    public static function insert(Document $document, array $links): void
    {
        $paragraphs = self::topLevel($document);
        foreach (array_slice($links, 0, self::slots(count($paragraphs), count($links))) as $i => $link) {
            $paragraphs[self::EVERY * ($i + 1) - 1]->insertAfter(new AlsoReadBlock($link['url'], $link['title']));
        }
    }

    /**
     * Plain-text stories (body_format text): the same placement on the rendered paragraphs.
     *
     * @param  list<string>  $paragraphsHtml
     * @param  list<array{url: string, title: string}>  $links
     * @return list<string>
     */
    public static function insertHtml(array $paragraphsHtml, array $links): array
    {
        $out = [];
        $links = array_slice($links, 0, self::slots(count($paragraphsHtml), count($links)));
        foreach ($paragraphsHtml as $i => $html) {
            $out[] = $html;
            if (($i + 1) % self::EVERY === 0 && isset($links[intdiv($i + 1, self::EVERY) - 1])) {
                $link = $links[intdiv($i + 1, self::EVERY) - 1];
                $out[] = self::html($link['url'], $link['title']);
            }
        }

        return $out;
    }

    /** The line itself: the headline is the link text, escaped like any text on the page. */
    public static function html(string $url, string $title): string
    {
        return '<p class="also-read"><strong>Also read:</strong> <a href="'.e($url).'">'.e($title).'</a></p>';
    }

    /** @return list<Paragraph> */
    private static function topLevel(Document $document): array
    {
        $found = [];
        foreach ($document->children() as $child) {
            if ($child instanceof Paragraph) {
                $found[] = $child;
            }
        }

        return $found;
    }
}
