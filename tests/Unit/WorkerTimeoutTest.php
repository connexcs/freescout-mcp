<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Upgrade\WorkerTimeout;
use PHPUnit\Framework\TestCase;

final class WorkerTimeoutTest extends TestCase
{
    public function testDeadlineKillsAHungOperationWithoutWorkerDaemonSupport(): void
    {
        if (!WorkerTimeout::isAvailable()) {
            if (getenv('CI')) { self::fail('CI must enable CLI PCNTL to verify the job deadline.'); }
            self::markTestSkipped('CLI PCNTL is unavailable locally; CI enables it explicitly.');
        }
        $code = 'require $argv[1]; \\Modules\\McpServer\\Upgrade\\WorkerTimeout::run(function () { sleep(20); }, 1);';
        $start = microtime(true);
        $process = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 2).'/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]); fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(124, proc_close($process), $error);
        self::assertLessThan(5, microtime(true) - $start);
    }
}
