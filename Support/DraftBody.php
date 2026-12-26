<?php

namespace Modules\McpServer\Support;

use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use Mcp\Exception\ToolCallException;

final class DraftBody
{
    public static function render(string $body, string $format): string
    {
        if (!mb_check_encoding($body, 'UTF-8')) { throw new ToolCallException('body must be valid UTF-8.'); }
        if ('plain' === $format) {
            return nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
        }
        if ('markdown' !== $format) { throw new ToolCallException('body_format must be plain or markdown.'); }
        $converter = new CommonMarkConverter([
            'html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 20,
        ]);
        // Outranks the core image renderer (priority 0): drafts must not embed images.
        $converter->getEnvironment()->addRenderer(Image::class, new ImageAltTextRenderer(), 10);
        $html = (string) $converter->convert($body);
        if (strlen($html) > 500000) { throw new ToolCallException('Rendered draft body is too large.'); }
        return $html;
    }
}
