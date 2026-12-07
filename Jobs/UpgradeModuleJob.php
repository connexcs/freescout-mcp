<?php

namespace Modules\McpServer\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\McpServer\Upgrade\UpgraderFactory;
use Modules\McpServer\Upgrade\WorkerTimeout;

/**
 * Runs the module upgrade in FreeScout's queue worker (the CLI account that owns the
 * files), never inside a web request. The outcome is recorded by UpgradeService.
 */
final class UpgradeModuleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** The worker is told not to retry; a failed update needs a human. */
    public $tries = 1;

    /** Below the worker's own --timeout of 1800 seconds. */
    public $timeout = 1500;

    private $requestId;

    public function __construct(string $requestId)
    {
        $this->requestId = $requestId;
    }

    public function handle()
    {
        try {
            if (!WorkerTimeout::isAvailable()) {
                $status = UpgraderFactory::status();
                if ($status->claim($this->requestId)) {
                    $status->forJob($this->requestId)->failed('The upgrade worker requires CLI PHP with PCNTL signal/alarm functions. Check the supervised queue worker configuration.');
                }
                return;
            }
            WorkerTimeout::run(function (): void { UpgraderFactory::service()->run($this->requestId); }, $this->timeout);
        } finally {
            // A failed migration may also leave new code installed. Never reuse this VM.
            UpgraderFactory::retireWorker();
        }
    }

    /** Called when the worker kills or aborts the job before it could record an outcome. */
    public function failed($exception = null)
    {
        UpgraderFactory::status()->failAborted($this->requestId, (int) getmypid(),
            'The update worker stopped unexpectedly. Check storage/logs and run recovery if an upgrade journal remains.');
    }
}
