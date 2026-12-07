<?php

namespace Modules\McpServer\Upgrade;

/** Everything the settings page needs, and the rules for when the button may be used. */
final class UpdatePanel
{
    private $checker;
    private $status;
    private $queueDriver;
    private $trafficGateReady;

    public function __construct(UpdateChecker $checker, UpgradeStatus $status, string $queueDriver, bool $trafficGateReady = true)
    {
        $this->trafficGateReady = $trafficGateReady;
        $this->checker = $checker;
        $this->status = $status;
        $this->queueDriver = strtolower(trim($queueDriver));
    }

    /** @return string|null why an update cannot be queued right now */
    public function startBlockedReason(?int $now = null): ?string
    {
        if (in_array($this->queueDriver, ['', 'sync', 'null'], true)) {
            return 'Updates run as a background job and need a real queue; the queue driver is "'.($this->queueDriver ?: 'unset').'".';
        }
        if (!$this->trafficGateReady) {
            return 'Drain and restart pre-gate HTTP workers, then configure MCP_SERVER_UPGRADE_TRAFFIC_GATE_READY before automated updates.';
        }
        if ($this->checker->requiresRecovery()) {
            return 'An interrupted update requires administrator recovery. Run php artisan mcpserver:upgrade --recover before retrying.';
        }
        if ($this->status->isBusy($now)) {
            return 'An update is already queued or running.';
        }

        $state = $this->checker->state();
        if ($state['installed'] === null) {
            return (string) $state['error'];
        }
        if ($state['latest'] === null) {
            return $state['error'] ? 'The last update check failed: '.$state['error'] : 'Check for updates first.';
        }
        if (!$state['update_available']) {
            return 'This module is already up to date.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function view(?int $now = null): array
    {
        $state = $this->checker->state(false, $now);
        $blocked = $this->startBlockedReason($now);

        return array_merge($state, [
            'blocked_reason' => $blocked,
            'can_start' => $blocked === null,
            'requires_recovery' => $this->checker->requiresRecovery(),
            'busy' => $this->status->isBusy($now),
            'status' => $this->status->read(),
        ]);
    }

    /** @return array<string, mixed> */
    public function statusPayload(?int $now = null): array
    {
        $status = $this->status->read();
        $status['busy'] = $this->status->isBusy($now);

        return $status;
    }
}
