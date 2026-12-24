<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\FakeHttpClient;
use Modules\McpServer\Tests\Support\FakeProcessRunner;
use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\PackageVerifier;
use Modules\McpServer\Upgrade\Release;
use Modules\McpServer\Upgrade\ReleaseSignature;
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
    private $trustedKeys = [];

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

    private function upgrader(?Release $latest = null, int $keep = 3, bool $trafficGateReady = true): Upgrader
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
            new ReleaseSignature($this->trustedKeys),
            $this->runner,
            $this->module,
            $this->root.'/storage/app/mcpserver/upgrade',
            $this->root.'/storage/app/mcpserver/backups',
            $this->root.'/storage/framework/mcpserver-upgrade.lock',
            $this->root.'/artisan',
            '/usr/bin/php',
            $keep,
            $trafficGateReady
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

    public function testInterruptedExchangeCanBeRecoveredBeforeOrAfterTheSyscall(): void
    {
        foreach ([false, true] as $swapped) {
            $staged = $this->root.'/storage/app/mcpserver/upgrade/interrupted/McpServer';
            if (!is_dir($staged.'/vendor')) { mkdir($staged.'/vendor', 0775, true); }
            file_put_contents($staged.'/module.json', json_encode(['alias' => 'mcpserver', 'version' => '1.2.0']));
            file_put_contents($staged.'/vendor/autoload.php', '<?php');
            $journal = $this->root.'/storage/framework/mcpserver-upgrade.lock.journal';
            if (!is_dir(dirname($journal))) { mkdir(dirname($journal), 0775, true); }
            file_put_contents($journal, json_encode(['module' => $this->module, 'staged' => $staged, 'from' => '1.1.0', 'to' => '1.2.0', 'phase' => 'prepared']));
            if ($swapped) { \Modules\McpServer\Upgrade\DirectoryExchange::swap($this->module, $staged); }
            self::assertTrue(UpgradeLock::isSwapping(substr($journal, 0, -8)));
            // A new upgrader instance models restart after the original process died.
            $this->upgrader()->recover();
            self::assertSame('1.1.0', $this->installedVersionOnDisk());
            self::assertFileExists($this->module.'/old-marker.txt');
            self::assertFileDoesNotExist($journal);
        }
    }

    public function testLiveSymlinkIsRejectedBeforeChangingAnything(): void
    {
        $target = $this->root.'/original';
        rename($this->module, $target);
        symlink($target, $this->module);
        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('Expected live symlink rejection.');
        } catch (UpgradeException $exception) {
            self::assertStringContainsString('installed Modules/McpServer directory', $exception->getMessage());
        }
        self::assertFileExists($target.'/old-marker.txt');
    }

    public function testCleanupUnlinksTopLevelSymlinkWithoutFollowingItsTarget(): void
    {
        $root = $this->root.'/storage/app/mcpserver/backups';
        mkdir($root, 0775, true);
        mkdir($root.'/target'); file_put_contents($root.'/target/keep', 'keep');
        symlink($root.'/target', $root.'/McpServer-link');
        $method = new \ReflectionMethod(Upgrader::class, 'removeTree');
        $method->invoke($this->upgrader(), $root.'/McpServer-link', $root);
        self::assertFalse(is_link($root.'/McpServer-link'));
        self::assertFileExists($root.'/target/keep');
    }

    public function testUpgradeRequiresInitialWorkerDrainAcknowledgment(): void
    {
        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('Drain and restart');
        $this->upgrader(null, 3, false)->upgrade($this->release, $this->log());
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

    public function testMigrationFailureRequiresReconciliationAndNeverRollsBackPendingSchema(): void
    {
        $this->runner->failOn = 'migrate';
        try { $this->upgrader()->upgrade($this->release, $this->log()); self::fail('Expected migration failure.'); }
        catch (UpgradeException $exception) { self::assertStringContainsString('Journal retained', $exception->getMessage()); }
        try { $this->upgrader()->recover(true); self::fail('Child confirmation is not database reconciliation.'); }
        catch (UpgradeException $exception) { self::assertStringContainsString('Manual reconciliation', $exception->getMessage()); }
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertCount(1, $this->runner->commands);
        $this->upgrader()->recover(true, true);
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertFalse(UpgradeLock::isSwapping($this->root.'/storage/framework/mcpserver-upgrade.lock'));
    }

    public function testUnexpectedMigrationErrorsRequireVerifiedRecovery(): void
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
            self::assertStringContainsString('Journal retained', $e->getMessage());
            self::assertStringContainsString('something unforeseen', $e->getMessage());
        }

        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertTrue(UpgradeLock::isSwapping($this->root.'/storage/framework/mcpserver-upgrade.lock'));
        $this->runner->onRun = null;
        $this->upgrader()->recover(true, true);
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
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

    public function testCacheClearFailureRetainsMigratedCodeAndRecoveryFinishesArchival(): void
    {
        $this->runner->failOn = 'freescout:clear-cache';
        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('expected a failure');
        } catch (UpgradeException $e) { self::assertStringContainsString('new code retained', $e->getMessage()); }
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        $journal = $this->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        $state = json_decode(file_get_contents($journal), true);
        self::assertSame('migrated', $state['phase']);
        $this->upgrader()->recover();
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertFileExists($state['backup'].'/old-marker.txt');
        self::assertFileDoesNotExist($journal);
    }

    public function testUnstoppedChildRetainsTheNewTreeAndJournalWithoutRollback(): void
    {
        $this->runner->onRun = function (): void {
            throw new \Modules\McpServer\Upgrade\UnstoppedProcessException(getmypid());
        };
        try {
            $this->upgrader()->upgrade($this->release, $this->log());
            self::fail('Expected a retained journal.');
        } catch (UpgradeException $exception) { self::assertStringContainsString('Journal retained', $exception->getMessage()); }
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertCount(1, $this->runner->commands, 'no rollback cache process may start');
        self::assertTrue(UpgradeLock::isSwapping($this->root.'/storage/framework/mcpserver-upgrade.lock'));
        try {
            $this->upgrader()->recover(true);
            self::fail('A live PID must block even confirmed recovery.');
        } catch (UpgradeException $exception) { self::assertStringContainsString('PID still exists', $exception->getMessage()); }
    }

    public function testRecoveryFinalizesAnAlreadyPublishedBackup(): void
    {
        try {
            $this->upgrader()->upgrade($this->release, function (string $line): void {
                if ('Cache cleared.' === $line) { throw new \RuntimeException('worker stopped before archival'); }
            });
            self::fail('Expected a completion journal.');
        } catch (UpgradeException $exception) { self::assertStringContainsString('new code retained', $exception->getMessage()); }
        $journal = $this->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        $state = json_decode(file_get_contents($journal), true);
        rename($state['staged'], $state['backup']);
        $this->upgrader()->recover();
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertFileExists($state['backup'].'/old-marker.txt');
        self::assertFileDoesNotExist($journal);
    }

    public function testPreparedRecoveryRetainsTheJournalWhenCacheClearFails(): void
    {
        $this->runner->failOn = 'freescout:clear-cache';
        try {
            $this->upgrader()->upgrade($this->release, function (string $line): void {
                if (str_starts_with($line, 'Swapped Modules/')) { throw new \RuntimeException('before migration'); }
            });
            self::fail('Expected failed recovery cache clearing.');
        } catch (UpgradeException $exception) { self::assertStringContainsString('clear-cache failed', $exception->getMessage()); }
        $lock = $this->root.'/storage/framework/mcpserver-upgrade.lock';
        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($lock.'.journal');
        self::assertTrue(UpgradeLock::isSwapping($lock));
        $this->upgrader()->recover();
        self::assertFileDoesNotExist($lock.'.journal');
        self::assertFalse(UpgradeLock::isSwapping($lock));
    }

    public function testLostPostMigrationCommitMarkerCannotAuthorizeOldCodeRollback(): void
    {
        $this->runner->failOn = 'freescout:clear-cache';
        try { $this->upgrader()->upgrade($this->release, $this->log()); } catch (UpgradeException $expected) {}
        $path = $this->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        $state = json_decode(file_get_contents($path), true);
        // Reproduce the durable state if migration succeeded but publishing its marker failed.
        $state['phase'] = 'migration_pending'; file_put_contents($path, json_encode($state));
        $count = count($this->runner->commands);
        try { $this->upgrader()->recover(true); self::fail('Ambiguous commit cannot authorize rollback.'); }
        catch (UpgradeException $exception) { self::assertStringContainsString('Manual reconciliation', $exception->getMessage()); }
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertCount($count, $this->runner->commands);
        self::assertFileExists($path);
        $this->upgrader()->recover(true, true);
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertFileExists($state['backup'].'/old-marker.txt');
    }

    public function testUnknownJournalPhaseCannotInvokeArtisanOrChangeCode(): void
    {
        $path = $this->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, json_encode(['phase' => 'future-or-corrupt']));
        try { $this->upgrader()->recover(true, true); self::fail('Expected phase rejection.'); }
        catch (UpgradeException $exception) { self::assertStringContainsString('Invalid recovery journal phase', $exception->getMessage()); }
        self::assertSame([], $this->runner->commands);
        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($path);
    }

    public function testUnstoppedRecoveryChildIsRecordedAndRemainsGuarded(): void
    {
        $this->runner->failOn = 'freescout:clear-cache';
        try { $this->upgrader()->upgrade($this->release, $this->log()); } catch (UpgradeException $expected) {}
        $this->runner->onRun = function (): void { throw new \Modules\McpServer\Upgrade\UnstoppedProcessException(getmypid()); };
        try { $this->upgrader()->recover(); self::fail('Expected blocked child recovery.'); }
        catch (UpgradeException $exception) { self::assertStringContainsString('child locks retained', $exception->getMessage()); }
        $path = $this->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        $state = json_decode(file_get_contents($path), true);
        self::assertSame(getmypid(), $state['pid']);
        self::assertTrue($state['uncertain_child']);
        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertTrue(UpgradeLock::isSwapping(substr($path, 0, -8)));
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

    /** Signs what is published for $release, or $signed when the signed bytes should differ. */
    private function sign(Release $release, string $keyPair, ?string $signed = null): Release
    {
        $signature = sodium_crypto_sign_detached($signed ?? $this->http->responses[$release->zipUrl], sodium_crypto_sign_secretkey($keyPair));
        $url = $release->zipUrl.'.sig';
        $this->http->responses[$url] = base64_encode($signature)."\n";

        return new Release($release->tag, $release->version, $release->zipUrl, $release->checksumUrl, $release->pageUrl, $release->notes, $url);
    }

    private function trust(string $keyPair): void
    {
        $this->trustedKeys[] = base64_encode(sodium_crypto_sign_publickey($keyPair));
    }

    private function assertUpgradeRejected(Release $release, string $message): void
    {
        try {
            $this->upgrader()->upgrade($release, $this->log());
            self::fail('Expected an UpgradeException.');
        } catch (UpgradeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame('1.1.0', $this->installedVersionOnDisk());
        self::assertFileExists($this->module.'/old-marker.txt');
        self::assertNotContains('Package validated and unpacked.', $this->logLines);
        self::assertSame([], $this->runner->commands);
    }

    public function testUpgradeAcceptsAReleaseSignedByATrustedKey(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $this->trust($keyPair);

        $this->upgrader()->upgrade($this->sign($this->release, $keyPair), $this->log());

        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertContains('Signature verified.', $this->logLines);
    }

    public function testUpgradeRejectsAReleaseSignedByAnotherKey(): void
    {
        $this->trust(sodium_crypto_sign_keypair());

        $this->assertUpgradeRejected($this->sign($this->release, sodium_crypto_sign_keypair()), 'Signature mismatch');
    }

    public function testUpgradeRejectsATamperedArchiveEvenWithAMatchingChecksum(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $this->trust($keyPair);

        // The published zip and checksum agree with each other; only the signature is for other bytes.
        $this->assertUpgradeRejected($this->sign($this->release, $keyPair, 'the original archive'), 'Signature mismatch');
        self::assertContains('Checksum verified.', $this->logLines);
    }

    public function testUpgradeRejectsAnUnsignedReleaseWhenAKeyIsTrusted(): void
    {
        $this->trust(sodium_crypto_sign_keypair());

        $this->assertUpgradeRejected($this->release, 'not signed');
    }

    public function testUpgradeWithoutTrustedKeysSaysTheSignatureWasNotVerified(): void
    {
        $this->upgrader()->upgrade($this->release, $this->log());

        self::assertSame('1.2.0', $this->installedVersionOnDisk());
        self::assertStringContainsString('not signature-verified', implode("\n", $this->logLines));
        self::assertNotContains('Signature verified.', $this->logLines);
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
