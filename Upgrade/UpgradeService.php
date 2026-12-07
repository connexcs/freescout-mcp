<?php

namespace Modules\McpServer\Upgrade;

/**
 * Runs one update for the queue job and records how it went. Never throws: the
 * outcome is in the status file, which is what the settings page shows.
 */
final class UpgradeService
{
    private $upgrader;
    private $status;
    private $checker;

    public function __construct(Upgrader $upgrader, UpgradeStatus $status, UpdateChecker $checker)
    {
        $this->upgrader = $upgrader;
        $this->status = $status;
        $this->checker = $checker;
    }

    public function run(?string $jobId = null): void
    {
        if ($jobId !== null) {
            if (!$this->status->claim($jobId)) { return; }
            $this->status = $this->status->forJob($jobId);
        } else { $this->status->running(); }

        try {
            if ($this->checker->requiresRecovery()) {
                throw new UpgradeException('An interrupted upgrade requires administrator recovery with mcpserver:upgrade --recover before another update.');
            }
            $state = $this->upgrader->check();
            if (!$state['update_available']) {
                $this->status->succeeded($state['installed'], $state['installed'], 'Already up to date.');

                return;
            }

            $result = $this->upgrader->upgrade($state['latest'], function (string $line): void {
                $this->status->log($line);
            });
            $this->status->succeeded($result['from'], $result['to']);
        } catch (UpgradeException $e) {
            $this->status->failed($e->getMessage());
        } catch (\Throwable $e) {
            $this->status->failed('Unexpected error ('.get_class($e).'): '.$e->getMessage());
        } finally {
            $this->checker->forget();
        }
    }
}
