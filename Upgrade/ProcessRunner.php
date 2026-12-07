<?php

namespace Modules\McpServer\Upgrade;

interface ProcessRunner
{
    /**
     * @param list<string> $command
     *
     * @return array{0: int, 1: string} exit code and combined stdout/stderr (tail only)
     *
     * @throws UpgradeException when the process cannot be started
     */
    public function run(array $command, string $workingDirectory, int $timeoutSeconds): array;
}
