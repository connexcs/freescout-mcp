<?php

namespace Modules\McpServer\Support;

use Mcp\Exception\ToolCallException;

final class TagEdit
{
    public const OWN_TRANSACTION_REQUIRED = 'MySQL tag edits require a fresh module-owned transaction; retry outside an existing transaction.';
    public const READ_COMMITTED_REQUIRED = 'PostgreSQL tag edits require a READ COMMITTED transaction; retry outside an existing higher-isolation transaction.';
    public const CREATION_DENIED = 'Global tag creation requires an administrator and MCP_SERVER_TAG_CREATION_ENABLED.';
    public const MIGRATION_REQUIRED = 'Run the MCP tag-lock migration before enabling tag creation.';
    public const LOOKUP_LIMIT = 'Tag lookup exceeded its safe scan limit; use an existing exact name or ask an administrator to configure MCP_SERVER_TAG_LOOKUP_SCAN_LIMIT.';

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
            $normalized[self::key($name)] = $name;
        }
        return array_values($normalized);
    }

    public static function key(string $name): string { return mb_convert_case(trim($name), MB_CASE_FOLD, 'UTF-8'); }

    public static function ids(array $current, array $requested, string $action): array
    {
        if ('add' === $action) { return array_values(array_unique(array_merge($current, $requested))); }
        if ('remove' === $action) { return array_values(array_diff($current, $requested)); }
        return $requested;
    }
}
