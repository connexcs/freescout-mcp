<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeHarness;
use Modules\McpServer\Upgrade\UpdateChecker;
use Modules\McpServer\Upgrade\UpgradeException;
use PHPUnit\Framework\TestCase;

final class UpdateCheckerTest extends TestCase
{
    private $h;

    protected function setUp(): void
    {
        $this->h = new UpgradeHarness('1.1.0');
    }

    protected function tearDown(): void
    {
        $this->h->cleanUp();
    }

    public function testNeverChecked(): void
    {
        $state = $this->h->checker()->state();

        self::assertSame('1.1.0', $state['installed']);
        self::assertNull($state['latest']);
        self::assertNull($state['checked_at']);
        self::assertFalse($state['update_available']);
        self::assertTrue($this->h->checker()->isStale());
        self::assertSame(0, $this->h->source->calls, 'reading the cache must not touch the network');
    }

    public function testRefreshStoresTheAnswerAndLaterReadsUseTheCache(): void
    {
        $this->h->publish('1.2.0');
        $checker = $this->h->checker();

        $state = $checker->state(true, 5000);

        self::assertSame('1.2.0', $state['latest']);
        self::assertTrue($state['update_available']);
        self::assertSame(5000, $state['checked_at']);
        self::assertStringContainsString('notes for 1.2.0', $state['notes']);
        self::assertSame('https://example.test/r', $state['page_url']);
        self::assertNull($state['error']);

        $again = $checker->state(true, 5100);
        self::assertSame('1.2.0', $again['latest']);
        self::assertSame(1, $this->h->source->calls);

        self::assertFalse($checker->isStale(5000 + UpdateChecker::TTL_SECONDS - 1));
        self::assertTrue($checker->isStale(5000 + UpdateChecker::TTL_SECONDS));
    }

    public function testInstalledVersionIsAlwaysReadFreshFromDisk(): void
    {
        $this->h->publish('1.2.0');
        $checker = $this->h->checker();
        self::assertTrue($checker->state(true)['update_available']);

        $this->h->setInstalled('1.2.0');

        self::assertFalse($checker->state()['update_available'], 'no stale "update available" after upgrading');
        self::assertSame('1.2.0', $checker->state()['installed']);
    }

    public function testAFailedCheckKeepsTheLastKnownAnswerAndBacksOff(): void
    {
        $this->h->publish('1.2.0');
        $checker = $this->h->checker();
        $checker->state(true, 1000);

        $this->h->source->error = new UpgradeException('GitHub is unreachable');
        $state = $checker->state(true, 1000 + UpdateChecker::TTL_SECONDS);

        self::assertSame('1.2.0', $state['latest']);
        self::assertSame('GitHub is unreachable', $state['error']);
        self::assertSame(1000 + UpdateChecker::TTL_SECONDS, $state['checked_at']);
        $checker->state(true, 1001 + UpdateChecker::TTL_SECONDS);
        self::assertSame(2, $this->h->source->calls, 'error backoff must survive repeated forced checks');
        self::assertFalse($checker->isStale(1000 + UpdateChecker::TTL_SECONDS + UpdateChecker::ERROR_TTL_SECONDS - 1));
        self::assertTrue($checker->isStale(1000 + UpdateChecker::TTL_SECONDS + UpdateChecker::ERROR_TTL_SECONDS));
    }

    public function testUnexpectedErrorsAreReportedWithoutLeakingTheirMessage(): void
    {
        $this->h->source->error = new \RuntimeException('secret internal detail');

        $state = $this->h->checker()->state(true);

        self::assertNull($state['latest']);
        self::assertStringContainsString('RuntimeException', $state['error']);
        self::assertStringNotContainsString('secret', $state['error']);
    }

    public function testCachePersistenceFailureIsReportedInsteadOfAcknowledgingAnUncachedRelease(): void
    {
        $this->h->publish('1.2.0');
        mkdir($this->h->cachePath(), 0775, true);
        $state = $this->h->checker()->state(true);
        self::assertStringContainsString('Cannot persist', $state['error']);
        self::assertNull($state['latest']);
        self::assertFalse($state['update_available']);
    }

    public function testForgetClearsTheCache(): void
    {
        $this->h->publish('1.2.0');
        $checker = $this->h->checker();
        $checker->state(true);

        $checker->forget();

        self::assertNull($checker->state()['latest']);
        self::assertTrue($checker->isStale());
    }

    public function testUnreadableInstalledVersionIsAnError(): void
    {
        unlink($this->h->module.'/module.json');

        $state = $this->h->checker()->state();

        self::assertNull($state['installed']);
        self::assertStringContainsString('installed version', $state['error']);
        self::assertFalse($state['update_available']);
    }
}
