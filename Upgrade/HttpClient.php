<?php

namespace Modules\McpServer\Upgrade;

interface HttpClient
{
    /** @throws UpgradeException */
    public function get(string $url, int $maxBytes): string;

    /** @throws UpgradeException */
    public function download(string $url, string $destination, int $maxBytes): void;
}
