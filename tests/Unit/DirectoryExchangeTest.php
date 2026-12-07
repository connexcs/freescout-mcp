<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\DirectoryExchange;
use PHPUnit\Framework\TestCase;

final class DirectoryExchangeTest extends TestCase
{
    public function testFreshPhpWorkersCanLoadDependenciesThroughoutExchanges(): void
    {
        $root = UpgradeFixtures::tempDir();
        try {
            foreach (['live', 'staged'] as $directory) {
                mkdir($root.'/'.$directory.'/vendor', 0775, true);
                file_put_contents($root.'/'.$directory.'/vendor/autoload.php', '<?php return true;');
            }
            // Repeated independent bootstraps avoid masking missing paths with require_once.
            $reader = 'for ($i = 0; $i < 150; ++$i) { if (true !== require $argv[1]."/vendor/autoload.php") { exit(8); } usleep(10000); }';
            $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $reader, $root.'/live'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            for ($i = 0; $i < 30; ++$i) { DirectoryExchange::swap($root.'/live', $root.'/staged'); }
            $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
            $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output.$error);
            self::assertSame('', $error);
        } finally { UpgradeFixtures::removeTree($root); }
    }
}
