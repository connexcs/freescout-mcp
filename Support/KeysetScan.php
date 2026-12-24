<?php

namespace Modules\McpServer\Support;

final class KeysetScan
{
    public const BATCH_SIZE = 200;

    /**
     * Lazily yield rows batch by batch, holding at most one batch in memory.
     *
     * @param callable $fetch receives the last row yielded (null at first) and the batch size,
     *                        and returns the next rows in a stable key order
     */
    public static function rows(callable $fetch, int $size = self::BATCH_SIZE): \Generator
    {
        $last = null;
        do {
            $batch = $fetch($last, $size);
            $count = count($batch);
            foreach ($batch as $row) { $last = $row; yield $row; }
            // Release this batch before the next one is loaded.
            unset($batch, $row);
        } while ($count === $size);
    }
}
