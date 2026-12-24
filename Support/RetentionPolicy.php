<?php

namespace Modules\McpServer\Support;

/**
 * Turns the mcpserver.retention settings into deletion cut-offs.
 *
 * A missing, empty, zero, negative or non-numeric setting yields no cut-off, so
 * a configuration mistake keeps data instead of deleting it.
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
        $days = is_numeric($value) ? (int) $value : 0;
        if ($days < 1) {
            return null;
        }

        return $this->now->modify('-'.min($days, self::MAX_DAYS).' days')->format('Y-m-d H:i:s');
    }
}
