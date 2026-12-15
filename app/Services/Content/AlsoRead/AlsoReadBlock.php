<?php

namespace App\Services\Content\AlsoRead;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * An automatic "Also read:" line inside a story (App\Services\Seo\RelatedStories): one link to a related story, whose
 * text is that story's own headline. Never parsed from the story's text: the renderer adds it after a paragraph.
 */
final class AlsoReadBlock extends AbstractBlock
{
    public function __construct(public readonly string $url, public readonly string $title)
    {
        parent::__construct();
    }
}
