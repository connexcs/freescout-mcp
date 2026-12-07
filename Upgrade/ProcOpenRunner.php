<?php

namespace Modules\McpServer\Upgrade;

final class ProcOpenRunner implements ProcessRunner
{
    private const MAX_OUTPUT_BYTES = 65536;

    public static function isAvailable(): bool
    {
        return function_exists('proc_open');
    }

    public function run(array $command, string $workingDirectory, int $timeoutSeconds): array
    {
        if (!self::isAvailable()) {
            throw new UpgradeException('proc_open is disabled in this PHP configuration, so artisan cannot be run.');
        }

        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $workingDirectory);
        if (!is_resource($process)) {
            throw new UpgradeException('Cannot start '.basename((string) ($command[0] ?? 'the process')).'.');
        }

        stream_set_blocking($pipes[1], false);
        $output = '';
        $exitCode = -1;
        $deadline = time() + $timeoutSeconds;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);
            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk) && $chunk !== '') {
                $output = substr($output.$chunk, -self::MAX_OUTPUT_BYTES);
            }

            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];

                break;
            }
            if (time() > $deadline) {
                proc_terminate($process, 9);
                $timedOut = true;
                $exitCode = 124;

                break;
            }

            usleep(100000);
        }

        $rest = stream_get_contents($pipes[1]);
        if (is_string($rest) && $rest !== '') {
            $output = substr($output.$rest, -self::MAX_OUTPUT_BYTES);
        }
        fclose($pipes[1]);
        proc_close($process);

        if ($timedOut) {
            $output .= "\n[timed out after ".$timeoutSeconds.'s]';
        }

        return [$exitCode, $output];
    }
}
