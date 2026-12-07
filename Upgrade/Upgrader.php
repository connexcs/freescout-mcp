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
    private $runner;
    private $moduleDir;
    private $workDir;
    private $backupDir;
    private $lockPath;
    private $artisan;
    private $php;
    private $keepBackups;

    public function __construct(
        ReleaseSource $releases,
        HttpClient $http,
        PackageVerifier $verifier,
        ProcessRunner $runner,
        string $moduleDir,
        string $workDir,
        string $backupDir,
        string $lockPath,
        string $artisan,
        string $php,
        int $keepBackups = 3
    ) {
        $this->releases = $releases;
        $this->http = $http;
        $this->verifier = $verifier;
        $this->runner = $runner;
        $this->moduleDir = rtrim($moduleDir, '/');
        $this->workDir = rtrim($workDir, '/');
        $this->backupDir = rtrim($backupDir, '/');
        $this->lockPath = $lockPath;
        $this->artisan = $artisan;
        $this->php = $php;
        $this->keepBackups = max(1, $keepBackups);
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
        $installed = $this->installedVersion();
        if (version_compare($release->version, $installed, '<=')) {
            throw new UpgradeException('Version '.$installed.' is installed; '.$release->version.' is not newer. Nothing to do.');
        }

        $this->preflight();

        // The old code keeps running after the swap, but PHP loads classes lazily from the
        // directory on disk, which by then holds the new release. Load what the failure
        // paths use now so the old and new versions are never mixed.
        class_exists(UpgradeException::class);
        class_exists(UpgradeLock::class);

        $lock = new UpgradeLock($this->lockPath);
        $lock->acquire();
        $jobDir = $this->workDir.'/'.date('YmdHis').'-'.bin2hex(random_bytes(4));

        try {
            $installed = $this->installedVersion();
            if (version_compare($release->version, $installed, '<=')) {
                throw new UpgradeException('The release is no longer newer than installed version '.$installed.'.');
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
            $staged = $this->verifier->extract($zip, $jobDir.'/extract', $release->version);
            $this->matchOwnership($staged, $this->moduleDir);
            $log('Package validated and unpacked.');

            if (!@mkdir($this->backupDir, 0750, true) && !is_dir($this->backupDir)) {
                throw new UpgradeException('Cannot create the backup directory '.$this->backupDir.'.');
            }
            $backup = $this->backupDir.'/McpServer-'.$installed.'-'.date('YmdHis');

            $lock->setPhase('swap');
            if (!@rename($this->moduleDir, $backup)) {
                throw new UpgradeException('Cannot move the current module aside; nothing was changed.');
            }
            if (!@rename($staged, $this->moduleDir)) {
                if (!@rename($backup, $this->moduleDir)) {
                    throw new UpgradeException('ROLLBACK FAILED: restore '.$backup.' to '.$this->moduleDir.' by hand.');
                }
                throw new UpgradeException('Cannot move the new module into place; the old one was restored.');
            }
            $log('Swapped Modules/McpServer to '.$release->version.' (previous version kept at '.$backup.').');

            try {
                $this->artisan(['migrate', '--force'], 300);
                $log('Migrations applied.');
                $this->artisan(['freescout:clear-cache'], 120);
                $log('Cache cleared.');
            } catch (\Throwable $e) {
                $this->rollback($backup, $jobDir, $log);

                $reason = $e instanceof UpgradeException ? $e->getMessage() : 'Unexpected error ('.get_class($e).').';

                throw new UpgradeException(
                    $reason.' Rolled back to '.$installed.'. The database was not rolled back; the migrations are additive.',
                    0,
                    $e
                );
            }

            $lock->setPhase('done');
            $this->pruneBackups();

            return ['from' => $installed, 'to' => $release->version, 'backup' => $backup];
        } finally {
            $lock->release();
            $this->removeTree($jobDir, $this->workDir);
        }
    }

    private function preflight(): void
    {
        if (basename($this->moduleDir) !== 'McpServer' || !is_dir($this->moduleDir)) {
            throw new UpgradeException('This command must run from an installed Modules/McpServer directory.');
        }
        if (!is_writable(dirname($this->moduleDir)) || !is_writable($this->moduleDir)) {
            throw new UpgradeException('Modules/ is not writable by this user. Run the command as the account that owns the FreeScout files.');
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

    /** @param callable(string): void $log */
    private function rollback(string $backup, string $jobDir, callable $log): void
    {
        $log('Failure after the swap; restoring the previous module ...');
        @rename($this->moduleDir, $jobDir.'/failed');
        if (!@rename($backup, $this->moduleDir)) {
            throw new UpgradeException('ROLLBACK FAILED: restore '.$backup.' to '.$this->moduleDir.' by hand.');
        }

        try {
            $this->artisan(['freescout:clear-cache'], 120);
        } catch (UpgradeException $e) {
            $log('Warning: clearing the cache after the rollback failed; run php artisan freescout:clear-cache.');
        }
        $log('Previous module restored.');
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
