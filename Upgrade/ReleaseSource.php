<?php

namespace Modules\McpServer\Upgrade;

interface ReleaseSource
{
    /** @throws UpgradeException */
    public function latest(): Release;
}
