<?php

namespace Modules\McpServer\Tests\Unit;

use Mcp\Exception\ToolCallException;
use Modules\McpServer\Support\AuthorizedPage;
use Modules\McpServer\Support\SearchSince;
use Modules\McpServer\Tests\Support\FakeReadRepository;
use Modules\McpServer\Tools\ReadToolService;
use PHPUnit\Framework\TestCase;

final class SearchPaginationTest extends TestCase
{
    public function testDatesAreInclusiveUtcBoundaries(): void
    {
        $now = new \DateTimeImmutable('2026-12-07T12:00:00Z');
        self::assertSame('2026-11-30 12:00:00', SearchSince::parse('7d', $now));
        self::assertSame('2026-12-06 12:00:00', SearchSince::parse('24h', $now));
        self::assertSame('2026-12-07 11:30:00', SearchSince::parse('30m', $now));
        self::assertSame('2026-12-07 11:00:00', SearchSince::parse('2026-12-07T12:00:00+01:00', $now));
    }

    /** @dataProvider invalidDates */
    public function testRejectsInvalidDates($value): void
    {
        $this->expectException(ToolCallException::class);
        SearchSince::parse($value, new \DateTimeImmutable());
    }

    public static function invalidDates(): array
    {
        return [['0d'], ['-7d'], ['1.5h'], ['tomorrow'], ['2026-02-30T00:00:00Z'], ['2026-01-01'], [null], ['9999999d'], ['0999-12-31T23:59:59Z'], ['9999-12-31T23:59:59-01:00'], ['1000-01-01T00:00:00+01:00'], ['2026-01-01T00:00:00+99:99']];
    }

    public function testDoesNotStopAtDeniedCandidateWindowOrCountDeniedRows(): void
    {
        $candidates = range(1200, 1);
        $visible = function ($id) { return in_array($id, [1100, 400, 2], true); };
        $page1 = AuthorizedPage::select($candidates, $visible, 2);
        self::assertSame(['rows' => [1100, 400], 'has_more' => true], $page1);
        self::assertSame(['rows' => [2], 'has_more' => false], AuthorizedPage::select($candidates, $visible, 2, 2));
        self::assertSame(['rows' => [2], 'has_more' => false], AuthorizedPage::select(range(399, 1), $visible, 2));
        self::assertSame(['rows' => [], 'has_more' => false], AuthorizedPage::select($candidates, function () { return false; }, 2));
    }

    public function testScanLimitRejectsAnUnfilledPage(): void
    {
        $scanned = 0;
        $candidates = (function () use (&$scanned) { foreach (range(1000, 1) as $id) { ++$scanned; yield $id; } })();
        try {
            // Skipped rows count towards the limit, which is what bounds deep numbered pages.
            AuthorizedPage::select($candidates, function () { return true; }, 10, 500, 100);
            self::fail('A deep page was not rejected.');
        } catch (ToolCallException $exception) {
            self::assertSame(AuthorizedPage::SCAN_LIMIT, $exception->getMessage());
        }
        self::assertSame(101, $scanned);
    }

    public function testScanLimitCountsDeniedRowsAndRejectsAPartialPage(): void
    {
        $this->expectException(ToolCallException::class);
        AuthorizedPage::select(range(200, 1), function ($id) { return 200 === $id; }, 2, 0, 100);
    }

    public function testScanLimitKeepsPagesFilledInTimeAndCompleteResults(): void
    {
        $all = function () { return true; };
        self::assertSame(['rows' => [10, 9], 'has_more' => true], AuthorizedPage::select(range(10, 1), $all, 2, 0, 5));
        // Filled exactly at the limit: more candidates exist, so the caller can continue by cursor.
        self::assertSame(['rows' => [10, 9], 'has_more' => true], AuthorizedPage::select(range(10, 1), $all, 2, 0, 2));
        // Exhausted exactly at the limit: a genuine last page, not a cut-off scan.
        self::assertSame(['rows' => [2, 1], 'has_more' => false], AuthorizedPage::select(range(5, 1), $all, 3, 3, 5));
    }

    public function testNumberedPagesHaveNoArbitraryTenThousandPageCap(): void
    {
        $result = (new ReadToolService(new FakeReadRepository()))->searchTickets(['page' => 10001, 'limit' => 1]);
        self::assertSame([], $result['items']);
    }

    /** @dataProvider invalidArguments */
    public function testRejectsAmbiguousPaginationAndAssigneeModes(array $arguments): void
    {
        $this->expectException(ToolCallException::class);
        (new ReadToolService(new FakeReadRepository()))->searchTickets($arguments);
    }

    public static function invalidArguments(): array
    {
        return [[['page' => 1, 'cursor' => '']], [['page' => 0]], [['page' => PHP_INT_MAX, 'limit' => 100]], [['assignee' => 'any', 'assignee_id' => 1]], [['assignee' => 'user']], [['state' => 'draft']], [['created_since' => null]], [['updated_since' => null]], [['assignee' => null]], [['state' => null]]];
    }
}
