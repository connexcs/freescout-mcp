<?php

namespace Modules\McpServer\Upgrade;

/**
 * One upgrade at a time, via flock (released by the OS if the process dies).
 * The lock file also records the current phase so that the MCP endpoint can
 * answer 503 while the module directory is being swapped, and only then.
 */
final class UpgradeLock
{
    public const SWAP_TTL_SECONDS = 900;

    private $path;
    private $handle;
    private $trafficHandle;
    private static $requestHandle;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public static function defaultPath(): string
    {
        return storage_path('framework/mcpserver-upgrade.lock');
    }

    public function acquire(): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UpgradeException('Cannot create the lock directory.');
        }

        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            throw new UpgradeException('Cannot open the upgrade lock file.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new UpgradeException('Another upgrade is already running.');
        }

        $this->handle = $handle;
        $this->setPhase('prepare');
    }

    /** Hold through the complete HTTP request, including provider bootstrap. */
    public static function acquireRequest(string $path): bool
    {
        if (is_resource(self::$requestHandle)) { return true; }
        $handle = @fopen($path.'.traffic', 'c+');
        if ($handle === false) { return false; }
        if (!flock($handle, LOCK_SH | LOCK_NB)) { fclose($handle); return false; }
        if (is_file($path.'.journal')) { flock($handle, LOCK_UN); fclose($handle); return false; }
        self::$requestHandle = $handle;
        register_shutdown_function(function () {
            if (is_resource(self::$requestHandle)) { flock(self::$requestHandle, LOCK_UN); fclose(self::$requestHandle); }
            self::$requestHandle = null;
        });
        return true;
    }

    public function acquireTrafficWrite(): void
    {
        if (is_resource($this->trafficHandle)) { return; }
        $handle = @fopen($this->path.'.traffic', 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) { fclose($handle); }
            throw new UpgradeException('Cannot acquire the traffic drain lock.');
        }
        $this->trafficHandle = $handle;
    }

    public function trafficHandle() { return $this->trafficHandle; }

    public function setPhase(string $phase): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        $temporary = $this->path.'.phase.'.bin2hex(random_bytes(8));
        $state = json_encode(['phase' => $phase, 'since' => time(), 'pid' => getmypid()]);
        if (@file_put_contents($temporary, $state) !== strlen($state) || !@rename($temporary, $this->path.'.phase')) {
            @unlink($temporary);
            throw new UpgradeException('Cannot publish the upgrade phase.');
        }
    }

    /** @internal Inherit this descriptor into upgrade helpers to survive worker death. */
    public function handle() { return $this->handle; }

    public function release(bool $unlock = true): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        if (is_resource($this->trafficHandle)) {
            if ($unlock) { flock($this->trafficHandle, LOCK_UN); }
            fclose($this->trafficHandle); $this->trafficHandle = null;
        }
        if ($unlock) {
            @unlink($this->path.'.phase');
            flock($this->handle, LOCK_UN);
        }
        fclose($this->handle);
        $this->handle = null;
        // Keep the stable lock inode so waiters cannot acquire different files.
    }

    /** True only while a live process holds the lock in the swap phase. */
    public static function isSwapping(string $path, ?int $now = null): bool
    {
        if (is_file($path.'.journal')) { return true; }
        if (!is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $state = is_file($path.'.phase') ? json_decode((string) file_get_contents($path.'.phase'), true) : null;
            if (!is_array($state) || ($state['phase'] ?? '') !== 'swap'
                || (($now ?? time()) - (int) ($state['since'] ?? 0)) > self::SWAP_TTL_SECONDS
            ) {
                return false;
            }

            if (flock($handle, LOCK_SH | LOCK_NB)) {
                flock($handle, LOCK_UN);

                return false;
            }

            return true;
        } finally {
            fclose($handle);
        }
    }
}
