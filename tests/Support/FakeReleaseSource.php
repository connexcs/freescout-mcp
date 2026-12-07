<?php

namespace Modules\McpServer\Tests\Support;

use Modules\McpServer\Upgrade\Release;
use Modules\McpServer\Upgrade\ReleaseSource;

final class FakeReleaseSource implements ReleaseSource
{
    /** @var Release|null */
    public $release;
    /** @var \Throwable|null */
    public $error;
    /** @var int */
    public $calls = 0;

    public function latest(): Release
    {
        $this->calls++;
        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->release;
    }
}
