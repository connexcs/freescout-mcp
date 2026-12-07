<?php

namespace Modules\McpServer\Upgrade;

final class ProcOpenRunner implements ProcessRunner
{
    private $lockHandle;
    private $trafficHandle;
    public function setLockHandle($handle, $trafficHandle = null): void { $this->lockHandle = $handle; $this->trafficHandle = $trafficHandle; }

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

        $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        if (is_resource($this->lockHandle)) { $descriptors[3] = $this->lockHandle; }
        if (is_resource($this->trafficHandle)) { $descriptors[4] = $this->trafficHandle; }
        // A private session permits termination of the complete artisan process group.
        $launch = array_merge(['python3', '-I', '-c', 'import os,sys; os.setsid(); os.execvp(sys.argv[1], sys.argv[1:])'], $command);
        $process = @proc_open($launch, $descriptors, $pipes, $workingDirectory);
        if (!is_resource($process)) {
            throw new UpgradeException('Cannot start '.basename((string) ($command[0] ?? 'the process')).'.');
        }

        stream_set_blocking($pipes[1], false);
        $output = '';
        $exitCode = -1;
        $deadline = time() + $timeoutSeconds;
        $timedOut = false;
        $abandoned = false;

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
                $timedOut = true;
                $exitCode = 124;
                // Hosts commonly list proc_terminate in disable_functions; then the
                // process cannot be stopped and is abandoned instead.
                if (function_exists('posix_kill')) {
                    $abandoned = !posix_kill(-(int) $status['pid'], 9);
                } else {
                    $abandoned = true;
                }

                break;
            }

            usleep(100000);
        }

        $rest = stream_get_contents($pipes[1]);
        if (is_string($rest) && $rest !== '') {
            $output = substr($output.$rest, -self::MAX_OUTPUT_BYTES);
        }
        fclose($pipes[1]);
        if ($timedOut && !$abandoned) {
            $until = microtime(true) + 5;
            do {
                $last = proc_get_status($process);
                if (!$last['running']) { break; }
                usleep(50000);
            } while (microtime(true) < $until);
            $abandoned = $last['running'];
        }
        if ($abandoned) { throw new UnstoppedProcessException((int) $status['pid']); }
        if (!$abandoned) {
            proc_close($process); // waits for the (now terminated) process; skipped when it could not be stopped
        }

        if ($timedOut) {
            $output .= "\n[timed out after ".$timeoutSeconds.'s'.($abandoned ? '; process termination was unavailable or failed, so the process was left running' : '').']';
        }

        return [$exitCode, $output];
    }
}
