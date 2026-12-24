<?php

namespace Modules\McpServer\Tests\Support;

/** In-memory stand-in for the Illuminate rate limiter methods the module uses. */
final class FakeRateLimiter
{
    /** @var array<string, int> */
    public $hits = [];

    public function tooManyAttempts($key, $maxAttempts, $decayMinutes = 1)
    {
        return ($this->hits[$key] ?? 0) >= $maxAttempts;
    }

    public function hit($key, $decayMinutes = 1)
    {
        return $this->hits[$key] = ($this->hits[$key] ?? 0) + 1;
    }

    public function availableIn($key)
    {
        return 42;
    }
}
