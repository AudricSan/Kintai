<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core\Services;

use kintai\Core\Services\DataMaintenanceLock;
use PHPUnit\Framework\TestCase;

final class DataMaintenanceLockTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kintai_lock_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        $this->path = $this->dir . '/data-maintenance.lock';
    }

    protected function tearDown(): void
    {
        putenv('KINTAI_STORAGE_PATH');
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testIsNotHeldByDefault(): void
    {
        $this->assertFalse((new DataMaintenanceLock($this->path))->isHeld());
    }

    public function testAcquireHoldsTheLockAndWritesTimeAndReason(): void
    {
        $lock = new DataMaintenanceLock($this->path);

        $lock->acquire('restore');

        $this->assertTrue($lock->isHeld());
        $data = json_decode((string) file_get_contents($this->path), true);
        $this->assertSame('restore', $data['reason']);
        $this->assertEqualsWithDelta(time(), $data['acquired_at'], 5);
    }

    public function testReleaseRemovesTheLockAndIsHarmlessWhenNotHeld(): void
    {
        $lock = new DataMaintenanceLock($this->path);
        $lock->acquire('restore');

        $lock->release();
        $lock->release();

        $this->assertFalse($lock->isHeld());
        $this->assertFileDoesNotExist($this->path);
    }

    public function testAcquireRefusesWhileAnotherValidLockIsHeld(): void
    {
        $lock = new DataMaintenanceLock($this->path);
        $lock->acquire('restore');

        $this->expectException(\RuntimeException::class);
        try {
            (new DataMaintenanceLock($this->path))->acquire('reset-data');
        } finally {
            $this->assertSame('restore', json_decode((string) file_get_contents($this->path), true)['reason']);
        }
    }

    public function testLockOlderThanTwoHoursIsStaleAndIgnored(): void
    {
        file_put_contents($this->path, json_encode(['acquired_at' => time() - DataMaintenanceLock::STALE_AFTER - 1, 'reason' => 'restore']));

        $this->assertFalse((new DataMaintenanceLock($this->path))->isHeld());
    }

    public function testLockJustUnderTwoHoursIsStillHeld(): void
    {
        file_put_contents($this->path, json_encode(['acquired_at' => time() - DataMaintenanceLock::STALE_AFTER + 60, 'reason' => 'restore']));

        $this->assertTrue((new DataMaintenanceLock($this->path))->isHeld());
    }

    public function testAcquireReplacesAStaleLock(): void
    {
        file_put_contents($this->path, json_encode(['acquired_at' => time() - DataMaintenanceLock::STALE_AFTER - 1, 'reason' => 'old']));
        $lock = new DataMaintenanceLock($this->path);

        $lock->acquire('reset-factory');

        $this->assertTrue($lock->isHeld());
        $this->assertSame('reset-factory', json_decode((string) file_get_contents($this->path), true)['reason']);
    }

    public function testUnreadableContentFallsBackOnFileTime(): void
    {
        file_put_contents($this->path, 'pas du json');
        $this->assertTrue((new DataMaintenanceLock($this->path))->isHeld());

        touch($this->path, time() - DataMaintenanceLock::STALE_AFTER - 10);
        $this->assertFalse((new DataMaintenanceLock($this->path))->isHeld());
    }

    public function testDefaultPathIsInStorageAndFollowsTheStorageOverride(): void
    {
        putenv('KINTAI_STORAGE_PATH=' . $this->dir);

        (new DataMaintenanceLock())->acquire('restore');

        $this->assertFileExists($this->dir . '/data-maintenance.lock');
    }
}
