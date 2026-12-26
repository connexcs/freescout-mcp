<?php

namespace Modules\McpServer\Upgrade;

/** Wires the upgrade classes to this FreeScout installation (paths, PHP binary, queue driver). */
final class UpgraderFactory
{
    public static function storageDir(): string
    {
        return storage_path('app/mcpserver');
    }

    public static function upgrader(?bool $trafficGateReady = null): Upgrader
    {
        $http = new CurlHttpClient();
        $signature = ReleaseSignature::shipped();

        return new Upgrader(
            new GitHubReleaseSource($http, GitHubReleaseSource::REPOSITORY, $signature->isRequired()),
            $http,
            new PackageVerifier(),
            $signature,
            new ProcOpenRunner(),
            dirname(__DIR__),
            self::storageDir().'/upgrade',
            self::storageDir().'/backups',
            UpgradeLock::defaultPath(),
            base_path('artisan'),
            PHP_SAPI === 'cli' ? PHP_BINARY : 'php',
            3,
            $trafficGateReady ?? (bool) config('mcpserver.upgrade_traffic_gate_ready', false)
        );
    }

    /** Laravel acknowledges the current job before honoring this graceful-exit flag. */
    public static function retireWorker(): void
    {
        app('queue.worker')->shouldQuit = true;
    }

    public static function status(): UpgradeStatus
    {
        return new UpgradeStatus(self::storageDir().'/upgrade-status.json');
    }

    public static function checker(): UpdateChecker
    {
        return new UpdateChecker(self::upgrader(), self::storageDir().'/update-check.json');
    }

    public static function service(): UpgradeService
    {
        return new UpgradeService(self::upgrader(), self::status(), self::checker());
    }

    public static function panel(): UpdatePanel
    {
        $connection = (string) config('queue.default', '');
        $driver = (string) config('queue.connections.'.$connection.'.driver', '');
        return new UpdatePanel(self::checker(), self::status(), $driver, (bool) config('mcpserver.upgrade_traffic_gate_ready', false));
    }
}
