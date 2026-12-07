<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\UpgradeException;
use Modules\McpServer\Upgrade\UpgradeLock;
use PHPUnit\Framework\TestCase;

final class UpgradeLockTest extends TestCase
{
    private $dir;

    protected function setUp(): void
    {
        $this->dir = UpgradeFixtures::tempDir();
    }

    protected function tearDown(): void
    {
        UpgradeFixtures::removeTree($this->dir);
    }

    public function testOnlyOneHolderAtATime(): void
    {
        $first = new UpgradeLock($this->dir.'/lock');
        $first->acquire();

        try {
            (new UpgradeLock($this->dir.'/lock'))->acquire();
            self::fail('second acquire should have failed');
        } catch (UpgradeException $e) {
            self::assertStringContainsString('Another upgrade', $e->getMessage());
        }

        $first->release();
        $again = new UpgradeLock($this->dir.'/lock');
        $again->acquire();
        $again->release();
        self::assertFileExists($this->dir.'/lock');
    }

    public function testInheritedDescriptorKeepsTheLockAfterParentClosesWithoutUnlocking(): void
    {
        $path = $this->dir.'/lock';
        $lock = new UpgradeLock($path); $lock->acquire();
        $process = proc_open(['python3', '-I', '-c', 'import time; time.sleep(0.5)'], [3 => $lock->handle()], $pipes);
        self::assertIsResource($process);
        $lock->release(false);
        try {
            (new UpgradeLock($path))->acquire();
            self::fail('Child must retain the exclusive lock.');
        } catch (UpgradeException $exception) { self::assertStringContainsString('already running', $exception->getMessage()); }
        self::assertSame(0, proc_close($process));
        $next = new UpgradeLock($path); $next->acquire(); $next->release();
    }

    public function testIsSwappingOnlyInTheSwapPhaseWhileHeld(): void
    {
        $path = $this->dir.'/lock';
        self::assertFalse(UpgradeLock::isSwapping($path), 'no lock file');

        $lock = new UpgradeLock($path);
        $lock->acquire();
        self::assertFalse(UpgradeLock::isSwapping($path), 'prepare phase must not block requests');

        $lock->setPhase('swap');
        self::assertTrue(UpgradeLock::isSwapping($path));

        $lock->setPhase('done');
        self::assertFalse(UpgradeLock::isSwapping($path));

        $lock->setPhase('swap');
        self::assertFalse(UpgradeLock::isSwapping($path, time() + UpgradeLock::SWAP_TTL_SECONDS + 5), 'stale swap marker');

        $lock->release();
        self::assertFalse(UpgradeLock::isSwapping($path));
    }

    public function testLeftoverSwapMarkerWithoutAHolderDoesNotBlock(): void
    {
        file_put_contents($this->dir.'/lock', json_encode(['phase' => 'swap', 'since' => time(), 'pid' => 1]));

        self::assertFalse(UpgradeLock::isSwapping($this->dir.'/lock'));
    }
}
