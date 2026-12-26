<?php

namespace Modules\McpServer\Security;

/**
 * Applies the per-source failure limit to an already evaluated credential.
 *
 * Taking the authentication outcome as input keeps the ordering explicit: a
 * valid token is never rejected because other clients sharing its source
 * address have exhausted the failure limit.
 */
final class FailedAuthenticationLimiter
{
    /** @var \Illuminate\Cache\RateLimiter */
    private $limiter;

    /** @param \Illuminate\Cache\RateLimiter $limiter */
    public function __construct($limiter)
    {
        $this->limiter = $limiter;
    }

    /**
     * Record a failed attempt, or return the seconds to wait when the source
     * has already reached the limit. Successful attempts are left untouched.
     */
    public function retryAfter(?AuthenticatedPrincipal $principal, string $key, int $maxAttempts): ?int
    {
        if (null !== $principal) {
            return null;
        }

        if ($this->limiter->tooManyAttempts($key, $maxAttempts, 1)) {
            return (int) $this->limiter->availableIn($key);
        }

        $this->limiter->hit($key, 1);

        return null;
    }
}
