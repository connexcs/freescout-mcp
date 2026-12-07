<?php

namespace Modules\McpServer\Support;

final class AuthorizedPage
{
    /** Skip and count only authorized rows; the iterable may scan any number of denied candidates. */
    public static function select(iterable $candidates, callable $visible, int $limit, int $skip = 0): array
    {
        $rows = [];
        foreach ($candidates as $row) {
            if (!$visible($row)) { continue; }
            if ($skip > 0) { --$skip; continue; }
            if (count($rows) === $limit) { return ['rows' => $rows, 'has_more' => true]; }
            $rows[] = $row;
        }
        return ['rows' => $rows, 'has_more' => false];
    }
}
