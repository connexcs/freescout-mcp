<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeHarness;
use Modules\McpServer\Upgrade\UpdatePanel;
use Modules\McpServer\Upgrade\UpgradeException;
use PHPUnit\Framework\TestCase;

final class UpdatePanelTest extends TestCase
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

    private function panel(string $queue = 'database'): UpdatePanel
    {
        return new UpdatePanel($this->h->checker(), $this->h->status(), $queue);
    }

    /** @dataProvider unusableQueues */
    public function testNeedsARealQueue(string $driver): void
    {
        $this->h->publish('1.2.0');
        $this->h->checker()->state(true);

        self::assertStringContainsString('queue', (string) $this->panel($driver)->startBlockedReason());
    }

    public static function unusableQueues(): array
    {
        return [['sync'], ['SYNC'], ['null'], ['']];
    }

    public function testBlockedUntilCheckedThenAllowedWhenNewer(): void
    {
        self::assertSame('Check for updates first.', $this->panel()->startBlockedReason());

        $this->h->publish('1.2.0');
        $this->h->checker()->state(true);

        self::assertNull($this->panel()->startBlockedReason());
        self::assertTrue($this->panel()->view()['can_start']);
    }

    public function testRecoveryJournalBlocksStartsAfterThePriorJobFailed(): void
    {
        $this->h->publish('1.2.0'); $this->h->checker()->state(true);
        $this->h->status()->failed('migration interrupted');
        $path = $this->h->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        mkdir(dirname($path), 0775, true); file_put_contents($path, '{}');
        self::assertStringContainsString('--recover', $this->panel()->startBlockedReason());
        self::assertFalse($this->panel()->view()['can_start']);
        self::assertTrue($this->panel()->view()['requires_recovery']);
    }

    public function testBlockedWhenAlreadyUpToDate(): void
    {
        $this->h->publish('1.1.0');
        $this->h->checker()->state(true);

        self::assertSame('This module is already up to date.', $this->panel()->startBlockedReason());
    }

    public function testBlockedWhileAnUpdateIsInFlight(): void
    {
        $this->h->publish('1.2.0');
        $this->h->checker()->state(true);
        $this->h->status()->tryQueue('Ann');

        $panel = $this->panel();
        self::assertSame('An update is already queued or running.', $panel->startBlockedReason());
        self::assertTrue($panel->view()['busy']);
        self::assertSame('queued', $panel->view()['status']['state']);
        self::assertTrue($panel->statusPayload()['busy']);
    }

    public function testBlockedWhenTheLastCheckFailedAndNothingIsKnown(): void
    {
        $this->h->source->error = new UpgradeException('GitHub is unreachable');
        $this->h->checker()->state(true);

        self::assertStringContainsString('GitHub is unreachable', (string) $this->panel()->startBlockedReason());
    }

    public function testViewCarriesWhatThePageNeeds(): void
    {
        $this->h->publish('1.2.0');
        $this->h->checker()->state(true, 1000);

        $view = $this->panel()->view(1100);

        foreach (['installed', 'latest', 'page_url', 'notes', 'update_available', 'checked_at', 'error', 'blocked_reason', 'can_start', 'busy', 'status'] as $key) {
            self::assertArrayHasKey($key, $view);
        }
        self::assertSame('1.1.0', $view['installed']);
        self::assertSame('1.2.0', $view['latest']);
        self::assertTrue($view['update_available']);
    }
}
