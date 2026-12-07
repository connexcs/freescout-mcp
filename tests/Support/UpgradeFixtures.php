<?php

namespace Modules\McpServer\Tests\Support;

/** Builds release archives and a fake FreeScout tree for the upgrade tests. */
final class UpgradeFixtures
{
    /**
     * @param array<string, string> $extra additional archive entries (name => contents)
     * @param list<string>          $omit  entries to leave out
     */
    public static function zip(string $path, string $version, array $extra = [], array $omit = [], string $alias = 'mcpserver'): string
    {
        $entries = [
            'McpServer/module.json' => json_encode(['name' => 'MCP Server', 'alias' => $alias, 'version' => $version]),
            'McpServer/version.txt' => $version."\n",
            'McpServer/vendor/autoload.php' => "<?php\n",
            'McpServer/Public/.gitkeep' => '',
            'McpServer/new-marker.txt' => $version,
        ];
        foreach ($omit as $name) {
            unset($entries[$name]);
        }

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (array_merge($entries, $extra) as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }

    /** Creates <root>/Modules/McpServer (the installed module) and <root>/artisan. */
    public static function freescout(string $root, string $installedVersion): string
    {
        $module = $root.'/Modules/McpServer';
        mkdir($module.'/vendor', 0775, true);
        file_put_contents($module.'/module.json', json_encode(['alias' => 'mcpserver', 'version' => $installedVersion]));
        file_put_contents($module.'/old-marker.txt', $installedVersion);
        file_put_contents($module.'/vendor/autoload.php', "<?php\n");
        file_put_contents($root.'/artisan', "<?php\n");

        return $module;
    }

    public static function tempDir(): string
    {
        $dir = sys_get_temp_dir().'/mcpserver-upgrade-test-'.bin2hex(random_bytes(6));
        mkdir($dir, 0775, true);

        return $dir;
    }

    public static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isLink() || !$item->isDir() ? unlink($item->getPathname()) : rmdir($item->getPathname());
        }
        rmdir($path);
    }
}
