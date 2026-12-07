<?php

namespace Modules\McpServer\Upgrade;

/** Enforce the job deadline even when a worker was started without Laravel's daemon alarm. */
final class WorkerTimeout
{
    public static function isAvailable(): bool
    {
        return PHP_SAPI === 'cli' && function_exists('pcntl_async_signals') && function_exists('pcntl_alarm')
            && function_exists('pcntl_signal') && function_exists('pcntl_signal_get_handler');
    }

    public static function run(callable $operation, int $seconds): void
    {
        if (!self::isAvailable()) { throw new UpgradeException('Upgrade queue workers require CLI PHP with PCNTL signal/alarm functions.'); }
        $async = pcntl_async_signals(); $handler = pcntl_signal_get_handler(SIGALRM);
        pcntl_async_signals(true);
        // Exit without unlocking inherited deployment descriptors or claiming a rollback.
        pcntl_signal(SIGALRM, function (): void { exit(124); });
        pcntl_alarm(max(1, $seconds));
        try { $operation(); }
        finally { pcntl_alarm(0); pcntl_signal(SIGALRM, $handler); pcntl_async_signals($async); }
    }
}
