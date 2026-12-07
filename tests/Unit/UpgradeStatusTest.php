<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\UpgradeStatus;
use PHPUnit\Framework\TestCase;

final class UpgradeStatusTest extends TestCase
{
    private $dir;
    private $status;

    protected function setUp(): void
    {
        $this->dir = UpgradeFixtures::tempDir();
        $this->status = new UpgradeStatus($this->dir.'/sub/status.json');
    }

    protected function tearDown(): void
    {
        UpgradeFixtures::removeTree($this->dir);
    }

    public function testStartsIdle(): void
    {
        self::assertSame('idle', $this->status->read()['state']);
        self::assertFalse($this->status->isBusy());
    }

    public function testQueueingExpiresAndReplacementsFenceOldOwners(): void
    {
        self::assertTrue($this->status->tryQueue('Ann', 1000));
        self::assertTrue($this->status->isBusy(1001));
        self::assertSame('queued', $this->status->read()['state']);
        self::assertSame('Ann', $this->status->read()['by']);

        self::assertFalse($this->status->tryQueue('Bob', 1002), 'second click while queued');

        $this->status->running(1003);
        self::assertFalse($this->status->tryQueue('Bob', 1004), 'while running');

        // Staleness counts from the last write (running() at 1003), not from the first request.
        self::assertTrue($this->status->isBusy(1003 + UpgradeStatus::STALE_AFTER_SECONDS - 1));
        self::assertFalse($this->status->isBusy(1003 + UpgradeStatus::STALE_AFTER_SECONDS));
        self::assertTrue($this->status->tryQueue('Bob', 1003 + UpgradeStatus::STALE_AFTER_SECONDS));
    }

    public function testDuplicateDeliveriesAndReplacedOwnersCannotChangeStatus(): void
    {
        $this->status->tryQueue('Ann', 1000);
        $old = $this->status->queuedId();
        self::assertTrue($this->status->claim($old, 1001));
        self::assertFalse($this->status->claim($old, 1002), 'duplicate delivery');
        $owner = $this->status->forJob($old);
        self::assertTrue($this->status->tryQueue('Bob', 1001 + UpgradeStatus::STALE_AFTER_SECONDS));
        $replacement = $this->status->queuedId();
        self::assertNotSame($old, $replacement);
        self::assertFalse($this->status->claim($old, 1002 + UpgradeStatus::STALE_AFTER_SECONDS));
        $owner->log('late log'); $owner->failed('late failure'); $owner->succeeded('1', '2');
        self::assertSame('Bob', $this->status->read()['by']);
        self::assertSame('queued', $this->status->read()['state']);
        self::assertSame([], $this->status->read()['log']);
        self::assertTrue($this->status->claim($replacement, 1003 + UpgradeStatus::STALE_AFTER_SECONDS));
    }

    public function testAbortedWorkerCanFailItsOwnRequestButNotAnotherDeliveryOrReplacement(): void
    {
        $this->status->tryQueue('Ann', 1000); $id = $this->status->queuedId();
        self::assertTrue($this->status->claim($id, 1001, 111));
        self::assertFalse($this->status->failAborted($id, 222, 'duplicate stopped'));
        self::assertSame('running', $this->status->read()['state']);
        self::assertTrue($this->status->failAborted($id, 111, 'owner stopped'));
        self::assertSame('failed', $this->status->read()['state']);
        $this->status->tryQueue('Bob');
        self::assertFalse($this->status->failAborted($id, 111, 'late callback'));
        self::assertSame('Bob', $this->status->read()['by']);
    }

    public function testStatusGuardFailureIsAnActionableStorageError(): void
    {
        mkdir($this->dir.'/blocked.guard');
        $status = new \Modules\McpServer\Upgrade\UpgradeStatus($this->dir.'/blocked');
        $this->expectException(\Modules\McpServer\Upgrade\UpgradeException::class);
        $this->expectExceptionMessage('storage permissions');
        $status->tryQueue('Ann');
    }

    public function testFailedCallbackCannotCancelAnUnclaimedRequest(): void
    {
        $this->status->tryQueue('Ann'); $id = $this->status->queuedId();
        self::assertFalse($this->status->failAborted($id, 111, 'unclaimed duplicate failed'));
        self::assertSame('queued', $this->status->read()['state']);
        self::assertTrue($this->status->claim($id, null, 222));
    }

    public function testEnqueueFailureCannotCancelAClaimedOrReplacementRequest(): void
    {
        $this->status->tryQueue('Ann'); $id = $this->status->queuedId();
        self::assertTrue($this->status->claim($id));
        self::assertFalse($this->status->failQueuedDispatch($id, 'acknowledgement failed'));
        self::assertSame('running', $this->status->read()['state']);
        self::assertTrue($this->status->isBusy());
        $this->status->forJob($id)->succeeded('1.1.0', '1.2.0');
        $this->status->tryQueue('Bob'); $replacement = $this->status->queuedId();
        self::assertFalse($this->status->failQueuedDispatch($id, 'late failure'));
        self::assertSame('queued', $this->status->read()['state']);
        self::assertTrue($this->status->failQueuedDispatch($replacement, 'not delivered'));
        self::assertSame('failed', $this->status->read()['state']);
    }

    public function testPersistenceFailureRejectsQueueing(): void
    {
        mkdir($this->dir.'/occupied');
        $status = new \Modules\McpServer\Upgrade\UpgradeStatus($this->dir.'/occupied');
        $this->expectException(\Modules\McpServer\Upgrade\UpgradeException::class);
        $status->tryQueue('Ann');
    }

    public function testSuccessAndFailureEndTheBusyState(): void
    {
        $this->status->tryQueue('Ann', 1000);
        $this->status->running(1001);
        $this->status->log('one');
        $this->status->succeeded('1.1.0', '1.2.0', '', 1002);

        $read = $this->status->read();
        self::assertSame('succeeded', $read['state']);
        self::assertSame('1.1.0', $read['from']);
        self::assertSame('1.2.0', $read['to']);
        self::assertSame('Ann', $read['by']);
        self::assertSame(['one'], $read['log']);
        self::assertFalse($this->status->isBusy(1003));

        self::assertTrue($this->status->tryQueue('Bob', 1004));
        $this->status->running(1005);
        $this->status->failed('it broke', 1006);
        self::assertSame('failed', $this->status->read()['state']);
        self::assertSame('it broke', $this->status->read()['message']);
        self::assertFalse($this->status->isBusy(1007));
    }

    public function testBoundsWhatItStores(): void
    {
        $this->status->tryQueue(str_repeat('n', 500), 1000);
        $this->status->running(1001);
        for ($i = 0; $i < 100; $i++) {
            $this->status->log('line '.$i.str_repeat('x', 500));
        }
        $this->status->failed(str_repeat('m', 5000), 1002);

        $read = $this->status->read();
        self::assertLessThanOrEqual(103, strlen($read['by']));
        self::assertLessThanOrEqual(803, strlen($read['message']));
        self::assertCount(30, $read['log']);
        self::assertStringStartsWith('line 99', end($read['log']));
        self::assertLessThanOrEqual(303, strlen($read['log'][0]));
    }

    public function testACorruptFileReadsAsIdle(): void
    {
        mkdir($this->dir.'/sub');
        file_put_contents($this->dir.'/sub/status.json', '{not json');

        self::assertSame('idle', $this->status->read()['state']);
        self::assertTrue($this->status->tryQueue('Ann'));
    }

    public function testUnknownStatesReadAsIdle(): void
    {
        mkdir($this->dir.'/sub');
        file_put_contents($this->dir.'/sub/status.json', json_encode(['state' => 'exploding', 'since' => time()]));

        self::assertSame('idle', $this->status->read()['state']);
    }
}
