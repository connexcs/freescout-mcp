<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeHarness;
use PHPUnit\Framework\TestCase;

final class UpgradeServiceTest extends TestCase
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

    private function onDisk(): string
    {
        return json_decode(file_get_contents($this->h->module.'/module.json'), true)['version'];
    }

    public function testRecordsASuccessfulUpdateAndForgetsTheStaleCheck(): void
    {
        $this->h->publish('1.2.0');
        $this->h->checker()->state(true);
        $this->h->status()->tryQueue('Ann');
        self::assertFileExists($this->h->cachePath());

        $this->h->service()->run();

        $status = $this->h->status()->read();
        self::assertSame('succeeded', $status['state']);
        self::assertSame('1.1.0', $status['from']);
        self::assertSame('1.2.0', $status['to']);
        self::assertSame('Ann', $status['by']);
        self::assertNotEmpty($status['log']);
        self::assertSame('1.2.0', $this->onDisk());
        self::assertFileDoesNotExist($this->h->cachePath(), 'the cached "update available" must not outlive the update');
        self::assertFalse($this->h->status()->isBusy());
    }

    public function testDuplicateDeliveryCannotOverwriteAnActiveOrCompletedRequest(): void
    {
        $this->h->publish('1.2.0');
        $status = $this->h->status();
        $status->tryQueue('Ann'); $id = $status->queuedId();
        $this->h->runner->onRun = function () use ($id): void {
            $this->h->service()->run($id);
            self::assertSame('running', $this->h->status()->read()['state']);
        };
        $this->h->service()->run($id);
        self::assertSame('succeeded', $status->read()['state']);
        $this->h->service()->run($id);
        self::assertSame('succeeded', $status->read()['state']);
        self::assertSame(2, count($this->h->runner->commands));
    }

    public function testPendingRecoveryCannotBeReportedAsAlreadyUpToDate(): void
    {
        $this->h->publish('1.1.0');
        $path = $this->h->root.'/storage/framework/mcpserver-upgrade.lock.journal';
        mkdir(dirname($path), 0775, true); file_put_contents($path, '{}');
        $this->h->service()->run();
        self::assertSame('failed', $this->h->status()->read()['state']);
        self::assertStringContainsString('--recover', $this->h->status()->read()['message']);
        self::assertSame([], $this->h->runner->commands);
        self::assertFileExists($path);
    }

    public function testAnUpToDateModuleIsNotTouched(): void
    {
        $this->h->publish('1.1.0');

        $this->h->service()->run();

        $status = $this->h->status()->read();
        self::assertSame('succeeded', $status['state']);
        self::assertSame('Already up to date.', $status['message']);
        self::assertFileExists($this->h->module.'/old-marker.txt');
        self::assertSame([], $this->h->runner->commands);
    }

    public function testAFailureIsRecordedNotThrown(): void
    {
        $this->h->publish('1.2.0', true);
        $this->h->status()->tryQueue('Ann');

        $this->h->service()->run();

        $status = $this->h->status()->read();
        self::assertSame('failed', $status['state']);
        self::assertStringContainsString('Checksum mismatch', $status['message']);
        self::assertSame('1.1.0', $this->onDisk());
        self::assertFalse($this->h->status()->isBusy(), 'a failed update must not block the next attempt');
    }

    public function testUncertainMigrationIsRecordedAsFailedAndKeptForRecovery(): void
    {
        $this->h->publish('1.2.0');
        $this->h->runner->failOn = 'migrate';

        $this->h->service()->run();

        $status = $this->h->status()->read();
        self::assertSame('failed', $status['state']);
        self::assertStringContainsString('Journal retained', $status['message']);
        self::assertSame('1.2.0', $this->onDisk());
        self::assertFileExists($this->h->module.'/new-marker.txt');
    }

    public function testUnexpectedErrorsAreRecordedToo(): void
    {
        $this->h->source->error = new \RuntimeException('boom');

        $this->h->service()->run();

        $status = $this->h->status()->read();
        self::assertSame('failed', $status['state']);
        self::assertStringContainsString('RuntimeException', $status['message']);
    }
}
