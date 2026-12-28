<?php

namespace Modules\McpServer\Tests\Support;

use Modules\McpServer\Upgrade\PackageVerifier;
use Modules\McpServer\Upgrade\Release;
use Modules\McpServer\Upgrade\ReleaseSignature;
use Modules\McpServer\Upgrade\UpdateChecker;
use Modules\McpServer\Upgrade\Upgrader;
use Modules\McpServer\Upgrade\UpgradeService;
use Modules\McpServer\Upgrade\UpgradeStatus;

/** A fake FreeScout tree plus the fakes needed to drive the upgrade classes. */
final class UpgradeHarness
{
    public $root;
    public $module;
    public $http;
    public $runner;
    public $source;

    public function __construct(string $installedVersion = '1.1.0')
    {
        $this->root = UpgradeFixtures::tempDir();
        $this->module = UpgradeFixtures::freescout($this->root, $installedVersion);
        $this->http = new FakeHttpClient();
        $this->runner = new FakeProcessRunner();
        $this->source = new FakeReleaseSource();
    }

    public function cleanUp(): void
    {
        UpgradeFixtures::removeTree($this->root);
    }

    /** Publishes $version to the fake GitHub and makes it the latest release. */
    public function publish(string $version, bool $wrongChecksum = false): Release
    {
        $base = 'https://github.com/connexcs/freescout-mcp/releases/download/v'.$version.'/';
        $name = 'McpServer-'.$version.'.zip';
        $zipFile = UpgradeFixtures::zip($this->root.'/published.zip', $version);
        $this->http->responses[$base.$name] = file_get_contents($zipFile);
        $this->http->responses[$base.$name.'.sha256'] = ($wrongChecksum ? str_repeat('a', 64) : hash_file('sha256', $zipFile)).'  '.$name."\n";
        unlink($zipFile);

        return $this->source->release = new Release('v'.$version, $version, $base.$name, $base.$name.'.sha256', 'https://example.test/r', 'notes for '.$version);
    }

    public function setInstalled(string $version): void
    {
        file_put_contents($this->module.'/module.json', json_encode(['alias' => 'mcpserver', 'version' => $version]));
    }

    public function upgrader(): Upgrader
    {
        return new Upgrader(
            $this->source,
            $this->http,
            new PackageVerifier(),
            new ReleaseSignature([]),
            $this->runner,
            $this->module,
            $this->root.'/storage/app/mcpserver/upgrade',
            $this->root.'/storage/app/mcpserver/backups',
            $this->root.'/storage/framework/mcpserver-upgrade.lock',
            $this->root.'/artisan',
            '/usr/bin/php',
            3,
            true
        );
    }

    public function statusPath(): string
    {
        return $this->root.'/storage/app/mcpserver/upgrade-status.json';
    }

    public function cachePath(): string
    {
        return $this->root.'/storage/app/mcpserver/update-check.json';
    }

    public function status(): UpgradeStatus
    {
        return new UpgradeStatus($this->statusPath());
    }

    public function checker(): UpdateChecker
    {
        return new UpdateChecker($this->upgrader(), $this->cachePath());
    }

    public function service(): UpgradeService
    {
        return new UpgradeService($this->upgrader(), $this->status(), $this->checker());
    }
}
