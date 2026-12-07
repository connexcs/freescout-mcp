<?php

namespace Modules\McpServer\Support;

use Mcp\Exception\ToolCallException;

final class TagEdit
{
    public static function names($tags, string $action): array
    {
        if (!in_array($action, ['add', 'remove', 'replace'], true)) { throw new ToolCallException('Invalid tag action.'); }
        if (!is_array($tags) || count($tags) > 50 || ('replace' !== $action && !$tags)) {
            throw new ToolCallException('tags must contain 1–50 names, or an empty list for replace.');
        }
        $normalized = [];
        foreach ($tags as $tag) {
            if (!is_string($tag) || !mb_check_encoding($tag, 'UTF-8') || '' === trim($tag) || mb_strlen($tag, 'UTF-8') > 191) {
                throw new ToolCallException('tags contains an invalid tag name.');
            }
            $name = trim($tag);
            $normalized[mb_strtolower($name, 'UTF-8')] = $name;
        }
        return array_values($normalized);
    }

    public static function ids(array $current, array $requested, string $action): array
    {
        if ('add' === $action) { return array_values(array_unique(array_merge($current, $requested))); }
        if ('remove' === $action) { return array_values(array_diff($current, $requested)); }
        return $requested;
    }
}
