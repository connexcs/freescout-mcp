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

    public function setPhase(string $phase): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        ftruncate($this->handle, 0);
        rewind($this->handle);
        fwrite($this->handle, json_encode(['phase' => $phase, 'since' => time(), 'pid' => getmypid()]));
        fflush($this->handle);
    }

    public function release(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
        @unlink($this->path);
    }

    /** True only while a live process holds the lock in the swap phase. */
    public static function isSwapping(string $path, ?int $now = null): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $state = json_decode((string) stream_get_contents($handle), true);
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
