<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Upgrade\ProcOpenRunner;
use PHPUnit\Framework\TestCase;

final class ProcOpenRunnerTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ProcOpenRunner::isAvailable()) {
            self::markTestSkipped('proc_open is disabled');
        }
    }

    public function testReturnsExitCodeAndCombinedOutput(): void
    {
        [$code, $output] = (new ProcOpenRunner())->run(
            [PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, " err"); exit(3);'],
            sys_get_temp_dir(),
            30
        );

        self::assertSame(3, $code);
        self::assertSame('out err', $output);
    }

    public function testSuccessIsExitZero(): void
    {
        [$code] = (new ProcOpenRunner())->run([PHP_BINARY, '-r', 'exit(0);'], sys_get_temp_dir(), 30);

        self::assertSame(0, $code);
    }

    public function testRunsInTheGivenDirectory(): void
    {
        [$code, $output] = (new ProcOpenRunner())->run([PHP_BINARY, '-r', 'echo getcwd();'], sys_get_temp_dir(), 30);

        self::assertSame(0, $code);
        self::assertSame(realpath(sys_get_temp_dir()), realpath($output));
    }

    public function testKeepsOnlyTheTailOfHugeOutput(): void
    {
        [$code, $output] = (new ProcOpenRunner())->run(
            [PHP_BINARY, '-r', 'echo str_repeat("a", 200000), "END";'],
            sys_get_temp_dir(),
            30
        );

        self::assertSame(0, $code);
        self::assertLessThanOrEqual(65536, strlen($output));
        self::assertStringEndsWith('END', $output);
    }

    public function testTimeoutReturns124AndDoesNotHang(): void
    {
        if (!function_exists('proc_terminate')) {
            self::markTestSkipped('proc_terminate is disabled; a timed-out process is abandoned instead');
        }

        $start = microtime(true);
        [$code, $output] = (new ProcOpenRunner())->run([PHP_BINARY, '-r', 'sleep(20);'], sys_get_temp_dir(), 1);

        self::assertSame(124, $code);
        self::assertStringContainsString('timed out', $output);
        self::assertLessThan(10, microtime(true) - $start);
    }
}
