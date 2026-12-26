<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Support\KeysetScan;
use PHPUnit\Framework\TestCase;

final class KeysetScanTest extends TestCase
{
    /** @dataProvider totals */
    public function testYieldsEveryRowOnceInBoundedBatches(int $total, int $expectedFetches): void
    {
        $fetches = 0;
        $rows = KeysetScan::rows($this->fetcher($total, $fetches), 10);
        self::assertSame($total > 0 ? range($total, 1) : [], iterator_to_array($rows, false));
        self::assertSame($expectedFetches, $fetches);
    }

    public static function totals(): array
    {
        return ['empty' => [0, 1], 'short batch' => [7, 1], 'exact batch' => [10, 2], 'several batches' => [25, 3]];
    }

    public function testDoesNotFetchPastTheRowTheCallerStopsAt(): void
    {
        $fetches = 0;
        foreach (KeysetScan::rows($this->fetcher(1000, $fetches), 10) as $row) {
            if (985 === $row) { break; }
        }
        self::assertSame(2, $fetches);
    }

    private function fetcher(int $total, int &$fetches): callable
    {
        return function (?int $last, int $size) use ($total, &$fetches): array {
            ++$fetches;
            $next = null === $last ? $total : $last - 1;
            return $next < 1 ? [] : range($next, max(1, $next - $size + 1));
        };
    }
}
