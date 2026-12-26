<?php

namespace Modules\McpServer\Support;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\Xml;

/** Replaces Markdown images with their alt text so viewing a draft never requests a model-supplied URL. */
final class ImageAltTextRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Image::assertInstanceOf($node);
        $alt = '';
        foreach ($node->iterator() as $child) {
            if ($child instanceof StringContainerInterface) { $alt .= $child->getLiteral(); }
            elseif ($child instanceof Newline) { $alt .= "\n"; }
        }

        return Xml::escape($alt);
    }
}
