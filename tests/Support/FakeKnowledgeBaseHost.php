<?php

namespace Modules\McpServer\Tests\Support;

/**
 * Stands in for the FreeScout classes KnowledgeBaseRepository::available() consults.
 * install() defines global aliases, so call it only from a test that runs in a separate process.
 */
final class FakeKnowledgeBaseHost
{
    private const COLUMNS = [
        'kb_articles' => ['id', 'mailbox_id', 'category_id', 'title', 'body'],
        'kb_categories' => ['id', 'mailbox_id', 'name', 'parent_id'],
    ];

    public static function install(): void
    {
        class_alias(self::class, 'App\Module');
        class_alias(self::class, 'Schema');
    }

    public static function isActive(string $alias): bool { return 'knowledgebase' === $alias; }

    public static function hasTable(string $table): bool { return isset(self::COLUMNS[$table]); }

    /** @return string[] */
    public static function getColumnListing(string $table): array { return self::COLUMNS[$table]; }
}
