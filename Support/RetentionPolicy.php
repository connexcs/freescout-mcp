<?php

namespace Modules\McpServer\Support;

/**
 * Turns the mcpserver.retention settings into deletion cut-offs.
 *
 * Only a positive integer, or a string of digits without a leading zero, yields
 * a cut-off. Anything else ("0", "", "-1", "3.5", " 30", "030", "30days", true)
 * yields none, so a configuration mistake keeps data instead of deleting it.
 */
final class RetentionPolicy
{
    private const MAX_DAYS = 36500;

    private $settings;
    private $now;

    /** @param array<string, mixed> $settings */
    public function __construct(array $settings, \DateTimeInterface $now)
    {
        $this->settings = $settings;
        $this->now = new \DateTimeImmutable($now->format('Y-m-d H:i:s'), $now->getTimezone());
    }

    /** Codes, and token families, that stopped being usable before this time may go. */
    public function oauthCutoff(): ?string
    {
        return $this->cutoff('oauth_days');
    }

    /** Dynamically registered clients created before this time may go when unused. */
    public function unusedClientCutoff(): ?string
    {
        return $this->cutoff('unused_client_days');
    }

    /** Idempotency rows completed before this time may go. */
    public function idempotencyCutoff(): ?string
    {
        return $this->cutoff('idempotency_days');
    }

    /** Audit rows created before this time may go. */
    public function auditCutoff(): ?string
    {
        return $this->cutoff('audit_days');
    }

    /** Formatted in the time zone of the supplied clock, matching how the rows are stored. */
    private function cutoff(string $key): ?string
    {
        $value = $this->settings[$key] ?? null;
        if (is_string($value) && 1 === preg_match('/\A[1-9][0-9]*\z/', $value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            return null;
        }

        return $this->now->modify('-'.min($value, self::MAX_DAYS).' days')->format('Y-m-d H:i:s');
    }
}
