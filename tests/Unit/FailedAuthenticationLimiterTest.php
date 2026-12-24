<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Security\AuthenticatedPrincipal;
use Modules\McpServer\Security\FailedAuthenticationLimiter;
use Modules\McpServer\Tests\Support\FakeMcpUser;
use Modules\McpServer\Tests\Support\FakeRateLimiter;
use PHPUnit\Framework\TestCase;

final class FailedAuthenticationLimiterTest extends TestCase
{
    private const KEY = 'mcpserver:auth:source';

    public function testValidTokenPassesWhileTheFailureLimitIsReached(): void
    {
        $rateLimiter = new FakeRateLimiter();
        $rateLimiter->hits[self::KEY] = 2;
        $limiter = new FailedAuthenticationLimiter($rateLimiter);

        self::assertNull($limiter->retryAfter($this->principal(), self::KEY, 2));
        self::assertSame(2, $rateLimiter->hits[self::KEY], 'A valid token must not change the failure count.');
        self::assertSame(42, $limiter->retryAfter(null, self::KEY, 2));
    }

    public function testFailuresAreCountedAndThrottledOnceTheLimitIsReached(): void
    {
        $rateLimiter = new FakeRateLimiter();
        $limiter = new FailedAuthenticationLimiter($rateLimiter);

        self::assertNull($limiter->retryAfter(null, self::KEY, 2));
        self::assertNull($limiter->retryAfter(null, self::KEY, 2));
        self::assertSame(2, $rateLimiter->hits[self::KEY]);

        self::assertSame(42, $limiter->retryAfter(null, self::KEY, 2));
        self::assertNull($limiter->retryAfter(null, 'mcpserver:auth:other', 2));
    }

    public function testValidTokenIsNotCountedAsAFailure(): void
    {
        $rateLimiter = new FakeRateLimiter();

        self::assertNull((new FailedAuthenticationLimiter($rateLimiter))->retryAfter($this->principal(), self::KEY, 1));
        self::assertSame([], $rateLimiter->hits);
    }

    private function principal(): AuthenticatedPrincipal
    {
        return new AuthenticatedPrincipal(new FakeMcpUser(true, false), (object) ['id' => 1]);
    }
}
