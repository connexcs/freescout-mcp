<?php

namespace Modules\McpServer\Tests\Support;

use Modules\McpServer\Upgrade\HttpClient;
use Modules\McpServer\Upgrade\UpgradeException;

final class FakeHttpClient implements HttpClient
{
    /** @var array<string, string> */
    public $responses = [];
    /** @var list<string> */
    public $requested = [];

    public function get(string $url, int $maxBytes): string
    {
        $this->requested[] = $url;
        if (!isset($this->responses[$url])) {
            throw new UpgradeException('unexpected GET '.$url);
        }

        return $this->responses[$url];
    }

    public function download(string $url, string $destination, int $maxBytes): void
    {
        $this->requested[] = $url;
        if (!isset($this->responses[$url])) {
            throw new UpgradeException('unexpected download '.$url);
        }
        file_put_contents($destination, $this->responses[$url]);
    }
}
