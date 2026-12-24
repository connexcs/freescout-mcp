<?php

namespace Modules\McpServer\Support;

use Mcp\Exception\ToolCallException;

/** Opt-in limits on the addresses a write tool can choose (restrict_recipients). */
final class RecipientRestriction
{
    public const NOT_ON_TICKET = 'Recipient restriction is enabled: to, cc and bcc may only contain addresses already on this ticket.';
    public const UNKNOWN_CUSTOMER = 'Recipient restriction is enabled: customer_email must belong to an existing customer you can access.';

    /**
     * @param array<int, mixed> $requested
     * @param array<int, mixed> $known
     */
    public static function assertKnown(array $requested, array $known): void
    {
        if (array_diff(self::normalize($requested), self::normalize($known))) {
            // Do not echo addresses: the message is returned to the model.
            throw new ToolCallException(self::NOT_ON_TICKET);
        }
    }

    /** @return string[] */
    private static function normalize(array $emails): array
    {
        return array_map(function ($email) { return is_string($email) ? mb_strtolower(trim($email)) : ''; }, $emails);
    }
}
