<?php

namespace Modules\McpServer\Upgrade;

/**
 * "Is a newer release published?", remembered in a small file so that opening the
 * settings page never waits on GitHub. Only the latest-release lookup is cached; the
 * installed version is always read from disk, so the answer is right the moment an
 * upgrade finishes.
 */
final class UpdateChecker
{
    public const TTL_SECONDS = 21600;
    public const ERROR_TTL_SECONDS = 900;

    private $upgrader;
    private $cachePath;

    public function __construct(Upgrader $upgrader, string $cachePath)
    {
        $this->upgrader = $upgrader;
        $this->cachePath = $cachePath;
    }

    /**
     * Cached answer; refreshes from GitHub only when $refresh is set.
     *
     * @return array{installed: ?string, latest: ?string, page_url: ?string, notes: string, update_available: bool, checked_at: ?int, error: ?string}
     */
    public function state(bool $refresh = false, ?int $now = null): array
    {
        $now = $now ?? time();
        $cache = $this->readCache();

        if ($refresh && $this->isStale($now)) {
            try { $cache = $this->refresh($now); }
            catch (UpgradeException $exception) { $cache['error'] = $exception->getMessage(); }
        }

        $installed = null;
        $error = $cache['error'] ?? null;
        try {
            $installed = $this->upgrader->installedVersion();
        } catch (UpgradeException $e) {
            $error = $e->getMessage();
        }

        $latest = $cache['latest'] ?? null;

        return [
            'installed' => $installed,
            'latest' => $latest,
            'page_url' => $cache['page_url'] ?? null,
            'notes' => (string) ($cache['notes'] ?? ''),
            'update_available' => $installed !== null && $latest !== null && version_compare($latest, $installed, '>'),
            'checked_at' => isset($cache['checked_at']) ? (int) $cache['checked_at'] : null,
            'error' => $error,
        ];
    }

    public function requiresRecovery(): bool { return $this->upgrader->hasRecoveryJournal(); }

    public function isStale(?int $now = null): bool
    {
        $cache = $this->readCache();
        if (!isset($cache['checked_at'])) {
            return true;
        }
        $ttl = ($cache['error'] ?? null) ? self::ERROR_TTL_SECONDS : self::TTL_SECONDS;

        return (($now ?? time()) - (int) $cache['checked_at']) >= $ttl;
    }

    public function forget(): void
    {
        @unlink($this->cachePath);
    }

    /** @return array<string, mixed> */
    private function refresh(int $now): array
    {
        try {
            $latest = $this->upgrader->check()['latest'];
            $cache = [
                'checked_at' => $now, 'latest' => $latest->version, 'page_url' => $latest->pageUrl,
                'notes' => $latest->notes, 'error' => null,
            ];
        } catch (UpgradeException $e) {
            $previous = $this->readCache();
            $cache = array_merge($previous, ['checked_at' => $now, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $previous = $this->readCache();
            $cache = array_merge($previous, ['checked_at' => $now, 'error' => 'Update check failed ('.get_class($e).').']);
        }

        $dir = dirname($this->cachePath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UpgradeException('Cannot persist the update cache; check storage permissions.');
        }
        $tmp = $this->cachePath.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode($cache, JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $this->cachePath)) {
            @unlink($tmp);
            throw new UpgradeException('Cannot persist the update cache; check storage permissions.');
        }

        return $cache;
    }

    /** @return array<string, mixed> */
    private function readCache(): array
    {
        $data = is_file($this->cachePath) ? json_decode((string) file_get_contents($this->cachePath), true) : null;

        return is_array($data) ? $data : [];
    }
}
