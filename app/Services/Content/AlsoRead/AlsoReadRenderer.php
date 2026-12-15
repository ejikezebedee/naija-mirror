<?php

namespace App\Services\Content\AlsoRead;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

final class AlsoReadRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (! $node instanceof AlsoReadBlock) {
            throw new \InvalidArgumentException('Expected an AlsoReadBlock, got '.$node::class);
        }

        return AlsoRead::html($node->url, $node->title);
    }
}
