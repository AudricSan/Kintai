<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Services\ShiftService;
use PHPUnit\Framework\TestCase;

final class ShiftServiceCalendarTest extends TestCase
{
    public function testOneReadKeepsOnlyRequestedUsersInTheirOrder(): void
    {
        $shifts = $this->createMock(ShiftRepositoryInterface::class);
        $shifts->expects($this->once())->method('findBetween')->with([4], '2026-12-01', '2026-12-31')->willReturn([
            ['id' => 1, 'user_id' => 1, 'shift_date' => '2026-12-02'],
            ['id' => 2, 'user_id' => 2, 'shift_date' => '2026-12-02'],
            ['id' => 3, 'user_id' => 9, 'shift_date' => '2026-12-02'],
            ['id' => 4, 'user_id' => null, 'shift_date' => '2026-12-03'],
        ]);

        $byDate = $this->service($shifts)->getCalendarData([2, 1], '2026-12-01', '2026-12-31', 4);

        $this->assertSame(['2026-12-02'], array_keys($byDate));
        $this->assertSame([2, 1], array_column($byDate['2026-12-02'], 'id'));
    }

    public function testNoUserMeansNoRead(): void
    {
        $shifts = $this->createMock(ShiftRepositoryInterface::class);
        $shifts->expects($this->never())->method('findBetween');

        $this->assertSame([], $this->service($shifts)->getCalendarData([], '2026-12-01', '2026-12-31'));
    }

    private function service(ShiftRepositoryInterface $shifts): ShiftService
    {
        return new ShiftService($shifts, $this->createStub(ShiftTypeRepositoryInterface::class), $this->createStub(UserRepositoryInterface::class));
    }
}
