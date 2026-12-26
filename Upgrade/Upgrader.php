<?php

namespace Modules\McpServer\Upgrade;

/**
 * Upgrades Modules/McpServer in place: download, verify, stage, swap, migrate,
 * clear the cache, and roll back the directory if anything after the swap fails.
 * The database is not rolled back (the module's migrations are additive).
 */
final class Upgrader
{
    private const MAX_PACKAGE_BYTES = 64 * 1024 * 1024;

    private $releases;
    private $http;
    private $verifier;
    private $signature;
    private $runner;
    private $moduleDir;
    private $workDir;
    private $backupDir;
    private $lockPath;
    private $artisan;
    private $php;
    private $keepBackups;
    private $activeLock;
    private $trafficLock;
    private $trafficGateReady;

    public function __construct(
        ReleaseSource $releases,
        HttpClient $http,
        PackageVerifier $verifier,
        ReleaseSignature $signature,
        ProcessRunner $runner,
        string $moduleDir,
        string $workDir,
        string $backupDir,
        string $lockPath,
        string $artisan,
        string $php,
        int $keepBackups = 3,
        bool $trafficGateReady = false
    ) {
        $this->releases = $releases;
        $this->http = $http;
        $this->verifier = $verifier;
        $this->signature = $signature;
        $this->runner = $runner;
        $this->moduleDir = rtrim($moduleDir, '/');
        $this->workDir = rtrim($workDir, '/');
        $this->backupDir = rtrim($backupDir, '/');
        $this->lockPath = $lockPath;
        $this->artisan = $artisan;
        $this->php = $php;
        $this->keepBackups = max(1, $keepBackups);
        $this->trafficGateReady = $trafficGateReady;
    }

    public function installedVersion(): string
    {
        $file = $this->moduleDir.'/module.json';
        $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $version = is_array($manifest) ? ($manifest['version'] ?? null) : null;

        if (!is_string($version) || !preg_match('/\A\d+\.\d+\.\d+\z/', $version)) {
            throw new UpgradeException('Cannot read the installed version from '.$file.'.');
        }

        return $version;
    }

    public function hasRecoveryJournal(): bool { return file_exists($this->lockPath.'.journal'); }

    /** @return array{installed: string, latest: Release, update_available: bool} */
    public function check(): array
    {
        $installed = $this->installedVersion();
        $latest = $this->releases->latest();

        return [
            'installed' => $installed,
            'latest' => $latest,
            'update_available' => version_compare($latest->version, $installed, '>'),
        ];
    }

    /**
     * @param callable(string): void $log
     *
     * @return array{from: string, to: string, backup: string}
     */
    public function upgrade(Release $release, callable $log): array
    {
        $this->preflight();

        $lock = new UpgradeLock($this->lockPath);
        $lock->acquire();
        $this->activeLock = $lock->handle();
        if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle($this->activeLock); }
        $retainChildLock = false;
        $preserveWork = false;
        $jobDir = $this->workDir.'/'.date('YmdHis').'-'.bin2hex(random_bytes(4));

        try {
            if (is_file($this->lockPath.'.journal')) {
                $lock->acquireTrafficWrite(); $this->trafficLock = $lock->trafficHandle();
                if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle($this->activeLock, $this->trafficLock); }
            }
            $this->recoverInterruptedSwap();
            $installed = $this->installedVersion();
            if (version_compare($release->version, $installed, '<=')) {
                throw new UpgradeException('The release is not newer than installed version '.$installed.'.');
            }
            if (!@mkdir($jobDir, 0700, true) && !is_dir($jobDir)) {
                throw new UpgradeException('Cannot create the work directory '.$this->workDir.'.');
            }

            $zip = $jobDir.'/'.$release->zipName();
            $log('Downloading '.$release->zipName().' ...');
            $this->http->download($release->zipUrl, $zip, self::MAX_PACKAGE_BYTES);
            $checksum = $this->http->get($release->checksumUrl, 4096);

            $this->verifier->verifyChecksum($zip, $checksum, $release->zipName());
            $log('Checksum verified.');
            $this->verifySignature($release, $zip, $log);
            $staged = $this->verifier->extract($zip, $jobDir.'/extract', $release->version);
            $this->matchOwnership($staged, $this->moduleDir);
            $log('Package validated and unpacked.');

            if (!@mkdir($this->backupDir, 0750, true) && !is_dir($this->backupDir)) {
                throw new UpgradeException('Cannot create the backup directory '.$this->backupDir.'.');
            }
            $backup = $this->backupDir.'/McpServer-'.$installed.'-'.date('YmdHis');

            // Probe the real host/filesystem before recording intent or touching live files.
            mkdir($jobDir.'/probe-a'); mkdir($jobDir.'/probe-b');
            DirectoryExchange::swap($jobDir.'/probe-a', $jobDir.'/probe-b', $this->activeLock);
            $lock->acquireTrafficWrite(); $this->trafficLock = $lock->trafficHandle();
            if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle($this->activeLock, $this->trafficLock); }
            $state = ['module' => $this->moduleDir, 'staged' => $staged, 'backup' => $backup, 'from' => $installed, 'to' => $release->version, 'phase' => 'prepared'];
            $this->writeJournal($state);
            $lock->setPhase('swap');
            try {
                DirectoryExchange::swap($this->moduleDir, $staged, $this->activeLock, $this->trafficLock);
                $log('Swapped Modules/McpServer to '.$release->version.'.');
                $state['phase'] = 'migration_pending'; $this->writeJournal($state);
                $this->artisan(['migrate', '--force'], 300);
                $state['phase'] = 'migrated'; $this->writeJournal($state);
                $log('Migrations applied.');
                $this->artisan(['freescout:clear-cache'], 120);
                $log('Cache cleared.');
            } catch (\Throwable $e) {
                if ($e instanceof UnstoppedProcessException) {
                    $retainChildLock = true;
                    $state['pid'] = $e->pid;
                    $state['uncertain_child'] = true;
                    $this->writeJournal($state);
                    throw new UpgradeException($e->getMessage().' Journal retained; MCP stays at 503. Use --recover only after stopping the child and checking database compatibility.', 0, $e);
                }
                if ('migrated' === $state['phase']) {
                    throw new UpgradeException('Migrations completed; new code retained. Run --recover to finish cache clearing and archival. '.$e->getMessage(), 0, $e);
                }
                if ('migration_pending' === $state['phase']) {
                    throw new UpgradeException('Migration may have partially changed the database. Journal retained; verify stopped children and database compatibility before --recover --confirm-children-stopped. '.$e->getMessage(), 0, $e);
                }
                $this->recoverInterruptedSwap(true);
                throw new UpgradeException('Upgrade failed ('.get_class($e).'): '.$e->getMessage().' Rolled back to '.$installed.'. The database was not rolled back.', 0, $e);
            }
            $this->finalizeJournal($state);
            $lock->setPhase('done');
            $this->pruneBackups();

            return ['from' => $installed, 'to' => $release->version, 'backup' => $backup];
        } catch (UnstoppedProcessException $exception) {
            $retainChildLock = true;
            $this->recordUnstoppedRecoveryChild($exception);
        } finally {
            $lock->release(!$retainChildLock);
            $this->activeLock = null; $this->trafficLock = null;
            if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle(null); }
            if (!$preserveWork && !is_file($this->lockPath.'.journal')) { $this->removeTree($jobDir, $this->workDir); }
        }
    }

    /** @param callable(string): void $log */
    private function verifySignature(Release $release, string $zip, callable $log): void
    {
        if (!$this->signature->isRequired()) {
            $log('The release was not signature-verified: this version of the module ships no trusted signing key.');

            return;
        }
        if ($release->signatureUrl === null) {
            throw new UpgradeException('The release is not signed, but this installation requires a signature. Nothing was changed.');
        }

        $this->signature->verify($zip, $this->http->get($release->signatureUrl, ReleaseSignature::MAX_FILE_BYTES));
        $log('Signature verified.');
    }

    /** Explicit operator recovery does not contact GitHub or require a newer release. */
    public function recover(bool $confirmedChildrenStopped = false, bool $confirmedMigrationsComplete = false): void
    {
        $this->preflight();
        $lock = new UpgradeLock($this->lockPath);
        $lock->acquire();
        $this->activeLock = $lock->handle();
        if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle($this->activeLock); }
        $retainChildLock = false;
        try {
            $lock->acquireTrafficWrite(); $this->trafficLock = $lock->trafficHandle();
            if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle($this->activeLock, $this->trafficLock); }
            $this->recoverInterruptedSwap($confirmedChildrenStopped, $confirmedMigrationsComplete);
        } catch (UnstoppedProcessException $exception) {
            $retainChildLock = true;
            $this->recordUnstoppedRecoveryChild($exception);
        } finally {
            $lock->release(!$retainChildLock); $this->activeLock = null; $this->trafficLock = null;
            if ($this->runner instanceof ProcOpenRunner) { $this->runner->setLockHandle(null); }
        }
    }

    private function preflight(): void
    {
        if (!$this->trafficGateReady) {
            throw new UpgradeException('Drain and restart all pre-gate HTTP workers before automated upgrades. Set MCP_SERVER_UPGRADE_TRAFFIC_GATE_READY after completing that setup, or pass --workers-drained.');
        }
        if (basename($this->moduleDir) !== 'McpServer' || is_link($this->moduleDir) || !is_dir($this->moduleDir)) {
            throw new UpgradeException('This command must run from an installed Modules/McpServer directory.');
        }
        if (!is_writable(dirname($this->moduleDir)) || !is_writable($this->moduleDir)) {
            throw new UpgradeException('Modules/ is not writable by this user. Run the command as the account that owns the FreeScout files.');
        }
        foreach ([$this->workDir, $this->backupDir] as $directory) {
            if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true))) {
                throw new UpgradeException('Cannot create a concrete upgrade directory: '.$directory);
            }
            if (stat($directory)['dev'] !== stat($this->moduleDir)['dev']) {
                throw new UpgradeException('Atomic upgrades require staging and backups on the same filesystem as Modules/McpServer; use a manual upgrade.');
            }
        }
        if (!is_file($this->artisan)) {
            throw new UpgradeException('Cannot find artisan at '.$this->artisan.'.');
        }
    }

    /** @param list<string> $arguments */
    private function artisan(array $arguments, int $timeout): void
    {
        [$code, $output] = $this->runner->run(array_merge([$this->php, $this->artisan], $arguments), dirname($this->artisan), $timeout);
        if ($code !== 0) {
            $tail = trim(substr($output, -600));

            throw new UpgradeException('artisan '.$arguments[0].' failed (exit '.$code.')'.($tail !== '' ? ': '.$tail : '.'));
        }
    }

    private function writeJournal(array $state): void
    {
        $path = $this->lockPath.'.journal';
        $temporary = $path.'.'.bin2hex(random_bytes(8));
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new UpgradeException('Cannot persist the upgrade recovery journal.');
        }
    }

    private function clearJournal(): void
    {
        if (is_file($this->lockPath.'.journal') && !@unlink($this->lockPath.'.journal')) {
            throw new UpgradeException('Cannot clear the upgrade recovery journal.');
        }
    }

    /** Called under the stable exclusive lock, before version checks or another swap. */
    private function recoverInterruptedSwap(bool $confirmedChildrenStopped = false, bool $confirmedMigrationsComplete = false): void
    {
        $path = $this->lockPath.'.journal';
        if (!is_file($path)) { return; }
        $state = json_decode((string) file_get_contents($path), true);
        if (!is_array($state) || !in_array($state['phase'] ?? null, ['prepared', 'migration_pending', 'migrated'], true)) {
            throw new UpgradeException('Invalid recovery journal phase; manual reconciliation is required.');
        }
        $staged = is_array($state) ? ($state['staged'] ?? '') : '';
        $work = realpath($this->workDir);
        $real = is_string($staged) ? realpath($staged) : false;
        if (is_array($state) && ($state['phase'] ?? '') === 'migrated' && !$real) {
            $this->artisan(['freescout:clear-cache'], 120);
            $this->finalizeJournal($state);
            return;
        }
        if (!is_array($state) || ($state['module'] ?? '') !== $this->moduleDir || !$work || !$real
            || is_link($staged) || strpos($real.'/', $work.'/') !== 0 || !isset($state['from'], $state['to'])) {
            throw new UpgradeException('Invalid recovery journal; operator recovery is required.');
        }
        if (isset($state['pid']) && is_dir('/proc/'.(int) $state['pid'])) {
            throw new UpgradeException('Recorded artisan PID still exists; stop it before recovery.');
        }
        if (($state['uncertain_child'] ?? false) && !$confirmedChildrenStopped) {
            throw new UpgradeException('Interrupted artisan work requires operator verification of stopped children before --recover --confirm-children-stopped.');
        }
        if ($state['phase'] === 'migration_pending') {
            // This also represents a successful migration whose commit-marker write failed.
            // Never infer that old code is compatible from this ambiguous durable state.
            if (!$confirmedChildrenStopped || !$confirmedMigrationsComplete || $this->installedVersion() !== $state['to']) {
                throw new UpgradeException('Manual reconciliation required: uncertain migration phases cannot roll back automatically. Repair/verify the database, then retain new code using --recover --confirm-children-stopped --confirm-migrations-complete.');
            }
            $state['phase'] = 'migrated';
            $this->writeJournal($state);
        }
        if (($state['phase'] ?? '') === 'migrated') {
            $this->artisan(['freescout:clear-cache'], 120);
            $this->finalizeJournal($state);
            return;
        }
        $liveVersion = $this->installedVersion();
        $manifest = json_decode((string) file_get_contents($staged.'/module.json'), true);
        if ($liveVersion === $state['to'] && ($manifest['version'] ?? '') === $state['from']) {
            DirectoryExchange::swap($this->moduleDir, $staged, $this->activeLock, $this->trafficLock);
        } elseif ($liveVersion !== $state['from'] || ($manifest['version'] ?? '') !== $state['to']) {
            throw new UpgradeException('Recovery versions do not match; operator recovery is required.');
        }
        $this->artisan(['freescout:clear-cache'], 120);
        $this->clearJournal();
    }

    private function recordUnstoppedRecoveryChild(UnstoppedProcessException $exception): void
    {
        $path = $this->lockPath.'.journal';
        $state = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (is_array($state)) {
            $state['pid'] = $exception->pid; $state['uncertain_child'] = true;
            $this->writeJournal($state);
        }
        throw new UpgradeException($exception->getMessage().' Recovery journal and child locks retained.', 0, $exception);
    }

    /** Archive publication is idempotent and remains journaled across process death. */
    private function finalizeJournal(array $state): void
    {
        $backup = $state['backup'] ?? '';
        $staged = $state['staged'] ?? '';
        $root = realpath($this->backupDir);
        if (($state['module'] ?? '') !== $this->moduleDir || $this->installedVersion() !== ($state['to'] ?? null)
            || !is_string($backup) || !$root || realpath(dirname($backup)) !== $root || is_link($backup)
            || !is_string($staged) || is_link($staged)) {
            throw new UpgradeException('Invalid completion journal; operator recovery is required.');
        }
        if (!is_dir($backup)) {
            $work = realpath($this->workDir); $source = realpath($staged);
            if (!$work || !$source || strpos($source.'/', $work.'/') !== 0
                || !@rename($staged, $backup)) {
                throw new UpgradeException('Cannot archive the previous module; completion journal retained.');
            }
        }
        $manifest = json_decode((string) file_get_contents($backup.'/module.json'), true);
        if (($manifest['version'] ?? null) !== ($state['from'] ?? null)) {
            throw new UpgradeException('Backup version mismatch; completion journal retained.');
        }
        $this->clearJournal();
    }

    private function matchOwnership(string $path, string $reference): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }

        $uid = fileowner($reference);
        $gid = filegroup($reference);
        if ($uid === false || $gid === false) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        @chown($path, $uid);
        @chgrp($path, $gid);
        foreach ($items as $item) {
            @chown($item->getPathname(), $uid);
            @chgrp($item->getPathname(), $gid);
        }
    }

    private function pruneBackups(): void
    {
        $backups = glob($this->backupDir.'/McpServer-*', GLOB_ONLYDIR) ?: [];
        usort($backups, static function (string $a, string $b): int {
            return strcmp(substr($b, -14), substr($a, -14));
        });

        foreach (array_slice($backups, $this->keepBackups) as $old) {
            $this->removeTree($old, $this->backupDir);
        }
    }

    /** Deletes $path only if it is inside $root; symlinks are unlinked, never followed. */
    private function removeTree(string $path, string $root): void
    {
        if (is_link($path)) {
            $parent = realpath(dirname($path)); $rootPath = realpath($root);
            if ($parent && $rootPath && strpos($parent.'/', $rootPath.'/') === 0) { @unlink($path); }
            return;
        }
        $real = realpath($path);
        $realRoot = realpath($root);
        if ($real === false || $realRoot === false || $real === $realRoot || strpos($real.'/', $realRoot.'/') !== 0) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($real);
    }
}
