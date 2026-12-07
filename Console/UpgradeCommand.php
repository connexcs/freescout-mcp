<?php

namespace Modules\McpServer\Console;

use Illuminate\Console\Command;
use Modules\McpServer\Upgrade\CurlHttpClient;
use Modules\McpServer\Upgrade\GitHubReleaseSource;
use Modules\McpServer\Upgrade\PackageVerifier;
use Modules\McpServer\Upgrade\ProcOpenRunner;
use Modules\McpServer\Upgrade\UpgradeException;
use Modules\McpServer\Upgrade\UpgradeLock;
use Modules\McpServer\Upgrade\Upgrader;

final class UpgradeCommand extends Command
{
    protected $signature = 'mcpserver:upgrade
        {--workers-drained : Confirm all HTTP workers predating the traffic gate were drained and restarted}
        {--confirm-migrations-complete : Confirm manual database reconciliation; keep the new code for an uncertain migration}
        {--confirm-children-stopped : Confirm stopped artisan children and database compatibility for an uncertain interrupted migration}
        {--recover : Recover an interrupted upgrade without contacting GitHub}
        {--check : Only report the installed and the latest published version}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Check for, and install, the latest published release of the FreeScout MCP module';

    public function handle()
    {
        if (!$this->option('recover') && !extension_loaded('curl')) {
            $this->error('Update checks need the PHP curl extension.'); return 1;
        }
        if ((!$this->option('check') || $this->option('recover')) && !ProcOpenRunner::isAvailable()) {
            $this->error('Upgrade and recovery need proc_open.'); return 1;
        }
        if (!$this->option('check') && !$this->option('recover') && !class_exists(\ZipArchive::class)) {
            $this->error('Upgrades need the PHP zip extension.'); return 1;
        }

        $storage = storage_path('app/mcpserver');
        $http = new CurlHttpClient();
        $upgrader = new Upgrader(
            new GitHubReleaseSource($http),
            $http,
            new PackageVerifier(),
            new ProcOpenRunner(),
            dirname(__DIR__),
            $storage.'/upgrade',
            $storage.'/backups',
            UpgradeLock::defaultPath(),
            base_path('artisan'),
            PHP_SAPI === 'cli' ? PHP_BINARY : 'php',
            3,
            (bool) ($this->option('workers-drained') || config('mcpserver.upgrade_traffic_gate_ready', false))
        );

        try {
            if ($this->option('recover')) {
                $upgrader->recover((bool) $this->option('confirm-children-stopped'), (bool) $this->option('confirm-migrations-complete'));
                $this->info('Recovery complete. Database migrations are not rolled back.');
                return 0;
            }
            $state = $upgrader->check();
            $latest = $state['latest'];

            $this->line('Installed: '.$state['installed']);
            $this->line('Latest:    '.$latest->version.' ('.$latest->pageUrl.')');

            if (!$state['update_available']) {
                $this->info('Already up to date.');

                return 0;
            }
            if ($this->option('check')) {
                $this->warn('An update is available. Run: php artisan mcpserver:upgrade');

                return 0;
            }

            if ($latest->notes !== '') {
                $this->line('');
                $this->line($latest->notes);
                $this->line('');
            }
            $this->warn('This replaces Modules/McpServer and keeps the old copy under storage/app/mcpserver/backups.');
            $this->warn('It does not back up the database. Take a database backup first if you have not.');

            if (!$this->option('yes') && !$this->confirm('Upgrade '.$state['installed'].' to '.$latest->version.' now?')) {
                $this->line('Cancelled; nothing was changed.');

                return 0;
            }

            $result = $upgrader->upgrade($latest, function (string $line) {
                $this->line($line);
            });
        } catch (UpgradeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info('Upgraded '.$result['from'].' to '.$result['to'].'.');
        $this->line('Check: curl -s -o /dev/null -w "%{http_code}\n" -X POST <your FreeScout URL>/mcp  (401 without a token is expected).');
        $this->line('OAuth connectors may need to disconnect and reconnect if the release notes say so.');

        return 0;
    }
}
