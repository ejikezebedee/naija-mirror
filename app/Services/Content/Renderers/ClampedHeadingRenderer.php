<?php

namespace App\Services\Content\Renderers;

use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/** Article pages own the h1; body headings are clamped to h2–h4. */
final class ClampedHeadingRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        Heading::assertInstanceOf($node);

        $level = max(2, min(4, $node->getLevel()));

        return new HtmlElement('h'.$level, [], $childRenderer->renderNodes($node->children()));
    }
}
