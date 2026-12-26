<?php

namespace Modules\McpServer\Support;

use Mcp\Exception\ToolCallException;

final class AuthorizedPage
{
    public const SCAN_LIMIT = 'Ticket search reached its scan limit before filling the page; narrow the filters, or continue with cursor (the next_cursor of an earlier page) instead of page.';

    /**
     * Skip and count only authorized rows. Without a scan limit the iterable may scan any number
     * of candidates; with one, denied and skipped candidates count towards it as well.
     */
    public static function select(iterable $candidates, callable $visible, int $limit, int $skip = 0, ?int $scanLimit = null): array
    {
        $rows = []; $scanned = 0;
        foreach ($candidates as $row) {
            if (null !== $scanLimit && ++$scanned > $scanLimit) {
                // An unfilled page must never be mistaken for the end of the results.
                if (count($rows) < $limit) { throw new ToolCallException(self::SCAN_LIMIT); }
                return ['rows' => $rows, 'has_more' => true];
            }
            if (!$visible($row)) { continue; }
            if ($skip > 0) { --$skip; continue; }
            if (count($rows) === $limit) { return ['rows' => $rows, 'has_more' => true]; }
            $rows[] = $row;
        }
        return ['rows' => $rows, 'has_more' => false];
    }
}
