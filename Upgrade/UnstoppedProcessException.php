<?php

namespace Modules\McpServer\Upgrade;

/** The caller must leave the deployment journal intact instead of rolling back. */
final class UnstoppedProcessException extends \RuntimeException
{
    public $pid;
    public function __construct(int $pid)
    {
        $this->pid = $pid;
        parent::__construct('Timed-out artisan process '.$pid.' could not be confirmed dead. Stop it before recovery.');
    }
}
