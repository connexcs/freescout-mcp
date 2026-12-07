<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\FakeHttpClient;
use Modules\McpServer\Tests\Support\FakeProcessRunner;
use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\PackageVerifier;
use Modules\McpServer\Upgrade\Release;
use Modules\McpServer\Upgrade\ReleaseSource;
use Modules\McpServer\Upgrade\UpgradeException;
use Modules\McpServer\Upgrade\UpgradeLock;
use Modules\McpServer\Upgrade\Upgrader;
use PHPUnit\Framework\TestCase;

final class UpgraderTest extends TestCase
{
    private const BASE = 'https://github.com/connexcs/freescout-mcp/releases/download/v1.2.0/';

    private $root;
    private $module;
    private $http;
    private $runner;
    private $release;
    private $logLines = [];

    protected function setUp(): void
    {
        $this->root = UpgradeFixtures::tempDir();
        $this->module = UpgradeFixtures::freescout($this->root, '1.1.0');
        $this->http = new FakeHttpClient();
        $this->runner = new FakeProcessRunner();
        $this->release = $this->publish('1.2.0');
    }

    protected function tearDown(): void
    {
        UpgradeFixtures::removeTree($this->root);
    }

    private function publish(string $version, bool $wrongChecksum = false): Release
    {
        $base = 'https://github.com/connexcs/freescout-mcp/releases/download/v'.$version.'/';
        $zipFile = UpgradeFixtures::zip($this->root.'/published.zip', $version);
        $name = 'McpServer-'.$version.'.zip';
        $hash = $wrongChecksum ? str_repeat('a', 64) : hash_file('sha256', $zipFile);
        $this->http->responses[$base.$name] = file_get_contents($zipFile);
        $this->http->responses[$base.$name.'.sha256'] = $hash.'  '.$name."\n";
        unlink($zipFile);

        return new Release('v'.$version, $version, $base.$name, $base.$name.'.sha256', 'https://example.test/r', 'notes');
    }

    private function upgrader(?Release $latest = null, int $keep = 3): Upgrader
    {
        $latest = $latest ?? $this->release;
        $source = new class($latest) implements ReleaseSource {
            private $release;

            public function __construct(Release $release)
            {
                $this->release = $release;
            }

            public function latest(): Release
            {
                return $this->release;
            }
        };

        return new Upgrader(
            $source,
            $this->http,
            new PackageVerifier(),
            $this->runner,
            $this->module,
            $this->root.'/storage/app/mcpserver/upgrade',
            $this->root.'/storage/app/mcpserver/backups',
            $this->root.'/storage/framework/mcpserver-upgrade.lock',
            $this->root.'/artisan',
            '/usr/bin/php',
            $keep
        );
    }

    private function log(): callable
    {
        return function (string $line): void {
            $this->logLines[] = $line;
        };
    }

    private function installedVersionOnDisk(): string
    {
        return json_decode(file_get_contents($this->module.'/module.json'), true)['version'];
    }

    public function testCheckReportsAnAvailableUpdate(): void
    {
        $state = $this->upgrader()->check();

        self::assertSame('1.1.0', $state['installed']);
        self::assertSame('1.2.0', $state['latest']->version);
        self::assertTrue($state['update_available']);
    }

    public function testCheckReportsUpToDate(): void
    {
        file_put_contents($this->module.'/module.json', json_encode(['alias' => 'mcpserver', 'version' => '1.2.0']));

        self::assertFalse($this->upgrader()->check()['update_available']);
    }

    public function testUpgradeSwapsMigratesClearsCacheAndKeepsABackup(): void
    {
        $lockPath = $this->root.'/storage/framework/mcpserver-upgrade.lock';
        $duringRun = [];
        $this->runner->onRun = function (array $command) use ($lockPath, &$duringRun): void {
            $duringRun[] = UpgradeLock::isSwapping($lockPath);
        };

        $result = $this->upgrader()->upgrade($this->release, $this->log());

        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertFileExists($this->module.'/new-marker.txt');
        self::assertFileDoesNotExist($this->module.'/old-marker.txt');

        self::assertSame('1.1.0', $result['from']);
        self::assertSame('1.2.0', $result['to']);
        self::assertDirectoryExists($result['backup']);
        self::assertFileExists($result['backup'].'/old-marker.txt');
        self::assertMatchesRegularExpression('/McpServer-1\.1\.0-\d{14}\z/', $result['backup']);

        self::assertSame([
            ['/usr/bin/php', $this->root.'/artisan', 'migrate', '--force'],
            ['/usr/bin/php', $this->root.'/artisan', 'freescout:clear-cache'],
        ], $this->runner->commands);
        self::assertSame([true, true], $duringRun, 'the endpoint must answer 503 while artisan runs on the swapped module');

        self::assertFalse(UpgradeLock::isSwapping($lockPath), 'lock released');
        self::assertSame([], glob($this->root.'/storage/app/mcpserver/upgrade/*'), 'work directory cleaned');
        self::assertSame(['.', '..', 'McpServer'], scandir($this->root.'/Modules'), 'no stray directory in Modules/');
    }

    public function testMigrationFailureRollsTheDirectoryBack(): void
    {
        $this->runner->failOn = 'migrate';

        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('artisan migrate failed', $e->getMessage());
            self::assertStringContainsString('Rolled back to 1.1.0', $e->getMessage());
        }

        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($this->module.'/old-marker.txt');
        self::assertFileDoesNotExist($this->module.'/new-marker.txt');
        self::assertSame(['.', '..', 'McpServer'], scandir($this->root.'/Modules'));
        self::assertFalse(UpgradeLock::isSwapping($this->root.'/storage/framework/mcpserver-upgrade.lock'));
        self::assertSame([], glob($this->root.'/storage/app/mcpserver/upgrade/*'));
        self::assertSame([], glob($this->root.'/storage/app/mcpserver/backups/*'), 'the restored backup is no longer a backup');

        $last = end($this->runner->commands);
        self::assertSame('freescout:clear-cache', $last[2], 'cache is cleared again after the rollback');
    }

    public function testAnyUnexpectedErrorAfterTheSwapAlsoRollsBack(): void
    {
        $this->runner->onRun = function (array $command): void {
            if (($command[2] ?? '') === 'migrate') {
                throw new \TypeError('something unforeseen');
            }
        };

        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('Unexpected error (TypeError)', $e->getMessage());
            self::assertStringContainsString('Rolled back to 1.1.0', $e->getMessage());
        }

        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($this->module.'/old-marker.txt');
        self::assertFalse(UpgradeLock::isSwapping($this->root.'/storage/framework/mcpserver-upgrade.lock'));
    }

    public function testPostSwapLoggerFailureRestoresTheOldDirectory(): void
    {
        try {
            $this->upgrader()->upgrade($this->release, function (string $line): void {
                if (str_starts_with($line, 'Swapped Modules/')) { throw new \RuntimeException('logger failed'); }
            });
            self::fail('Expected logger failure.');
        } catch (UpgradeException $exception) {
            self::assertStringContainsString('Rolled back', $exception->getMessage());
        }
        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($this->module.'/old-marker.txt');
    }

    public function testCacheClearFailureAlsoRollsBack(): void
    {
        $this->runner->failOn = 'freescout:clear-cache';

        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('Rolled back', $e->getMessage());
        }

        self::assertSame('1.1.0', $this->installedVersionOnDisk());
    }

    public function testBadChecksumChangesNothing(): void
    {
        $release = $this->publish('1.2.0', true);

        try {
            $this->upgrader($release)->upgrade($release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('Checksum mismatch', $e->getMessage());
        }

        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($this->module.'/old-marker.txt');
        self::assertSame([], $this->runner->commands);
        self::assertFalse(UpgradeLock::isSwapping($this->root.'/storage/framework/mcpserver-upgrade.lock'));
        self::assertSame([], glob($this->root.'/storage/app/mcpserver/upgrade/*'));
    }

    public function testRefusesWhenNotNewer(): void
    {
        file_put_contents($this->module.'/module.json', json_encode(['alias' => 'mcpserver', 'version' => '1.2.0']));

        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('not newer', $e->getMessage());
        }

        self::assertSame([], $this->http->requested, 'nothing is downloaded');
    }

    public function testRefusesToRunTwiceAtOnce(): void
    {
        $other = new UpgradeLock($this->root.'/storage/framework/mcpserver-upgrade.lock');
        $other->acquire();

        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('Another upgrade', $e->getMessage());
        } finally {
            $other->release();
        }

        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertSame([], $this->http->requested);
    }

    public function testKeepsOnlyTheNewestBackups(): void
    {
        $backups = $this->root.'/storage/app/mcpserver/backups';
        foreach (['McpServer-1.0.0-20260101000000', 'McpServer-1.0.1-20260102000000', 'McpServer-1.0.2-20260103000000'] as $old) {
            mkdir($backups.'/'.$old, 0775, true);
            file_put_contents($backups.'/'.$old.'/f', 'x');
        }

        $result = $this->upgrader(null, 2)->upgrade($this->release, $this->log());

        $left = array_map('basename', glob($backups.'/McpServer-*'));
        sort($left);
        self::assertSame(['McpServer-1.0.2-20260103000000', basename($result['backup'])], $left);
    }

    public function testRefusesAModuleDirectoryNotCalledMcpServer(): void
    {
        $other = $this->root.'/Modules/Other';
        mkdir($other, 0775, true);
        file_put_contents($other.'/module.json', json_encode(['alias' => 'mcpserver', 'version' => '1.1.0']));
        $this->module = $other;

        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('installed Modules/McpServer', $e->getMessage());
        }

        self::assertSame([], $this->http->requested);
        self::assertFileExists($other.'/module.json');
    }
}
