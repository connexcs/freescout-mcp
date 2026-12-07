<?php

namespace Modules\McpServer\Tests\Support;

use Modules\McpServer\Upgrade\ProcessRunner;

final class FakeProcessRunner implements ProcessRunner
{
    /** @var list<list<string>> */
    public $commands = [];
    /** @var string|null artisan sub-command that should fail on its first run */
    public $failOn;
    /** @var callable|null called with the command, before the result is returned */
    public $onRun;

    public function run(array $command, string $workingDirectory, int $timeoutSeconds): array
    {
        $this->commands[] = $command;
        if ($this->onRun !== null) {
            ($this->onRun)($command);
        }

        if ($this->failOn !== null && ($command[2] ?? null) === $this->failOn) {
            $this->failOn = null;

            return [1, "boom\nSQLSTATE[HY000]: example failure"];
        }

        return [0, 'ok'];
    }
}
