<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Services\ShiftOverlaps;
use PHPUnit\Framework\TestCase;

final class ShiftOverlapsTest extends TestCase
{
    private static function shift(int $id, int $userId, string $date, string $start, string $end, int $crossMidnight = 0): array
    {
        return ['id' => $id, 'user_id' => $userId, 'shift_date' => $date, 'start_time' => $start, 'end_time' => $end, 'cross_midnight' => $crossMidnight];
    }

    public function testPairsReturnsEveryOverlapWithItsDuration(): void
    {
        $pairs = ShiftOverlaps::pairs([
            self::shift(3, 5, '2026-12-01', '16:00', '20:00'),
            self::shift(1, 5, '2026-12-01', '09:00', '17:00'),
            self::shift(2, 5, '2026-12-01', '10:00', '11:30'),
        ]);

        $this->assertSame([[1, 2, 90], [1, 3, 60]], array_map(
            static fn(array $p): array => [$p['shift_a']['id'], $p['shift_b']['id'], $p['overlap_minutes']],
            $pairs
        ));
    }

    public function testAShiftPastMidnightOverlapsTheNextDay(): void
    {
        $night   = self::shift(1, 5, '2026-12-01', '22:00', '06:00', 1);
        $morning = self::shift(2, 5, '2026-12-02', '05:00', '09:00');

        $this->assertTrue(ShiftOverlaps::overlap($night, $morning));
        $this->assertSame(60, ShiftOverlaps::pairs([$morning, $night])[0]['overlap_minutes']);
    }

    public function testBackToBackShiftsOtherEmployeesAndOpenShiftsDoNotConflict(): void
    {
        $shifts = [
            self::shift(1, 5, '2026-12-01', '09:00', '12:00'),
            self::shift(2, 5, '2026-12-01', '12:00', '15:00'),
            self::shift(3, 6, '2026-12-01', '09:00', '15:00'),
            self::shift(4, 0, '2026-12-01', '09:00', '15:00'),
            self::shift(5, 0, '2026-12-01', '09:00', '15:00'),
        ];

        $this->assertSame([], ShiftOverlaps::pairs($shifts));
        $this->assertFalse(ShiftOverlaps::overlap($shifts[0], $shifts[1]));
        $this->assertFalse(ShiftOverlaps::overlap($shifts[0], $shifts[2]));
        $this->assertFalse(ShiftOverlaps::overlap($shifts[3], $shifts[4]));
    }
}
