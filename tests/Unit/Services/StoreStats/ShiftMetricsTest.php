<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services\StoreStats;

use kintai\Core\Services\StoreStats\ShiftMetrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShiftMetricsTest extends TestCase
{
    /** @return array<string, array{list<int|float>, float}> */
    public static function hours(): array
    {
        return [
            'aucun employé'      => [[], 0.0],
            'un seul employé'    => [[40], 0.0],
            'aucune heure'       => [[0, 0], 0.0],
            'répartition égale'  => [[10, 10, 10], 0.0],
            'tout sur un seul'   => [[0, 0, 0, 40], 0.75],
            'ordre indifférent'  => [[40, 0, 0, 0], 0.75],
        ];
    }

    #[DataProvider('hours')]
    public function testGini(array $hours, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, ShiftMetrics::gini($hours), 1e-9);
    }

    public function testConsecutiveRunsCrossMonthAndYear(): void
    {
        $this->assertSame([], ShiftMetrics::consecutiveRuns([]));
        $this->assertSame([1], ShiftMetrics::consecutiveRuns(['2026-12-24']));
        $this->assertSame([3, 1, 2], ShiftMetrics::consecutiveRuns([
            '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-03', '2027-01-10', '2027-01-11',
        ]));
    }

    public function testClockChangeDoesNotBreakARun(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $this->assertSame([4], ShiftMetrics::consecutiveRuns(['2026-10-24', '2026-10-25', '2026-10-26', '2026-10-27']));
            $this->assertSame([3, 1], ShiftMetrics::consecutiveRuns(['2026-03-28', '2026-03-29', '2026-03-30', '2026-04-01']));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testNewYearStaysInItsWeek(): void
    {
        $this->assertSame('2026-53', ShiftMetrics::isoWeek('2026-12-31'));
        $this->assertSame('2026-53', ShiftMetrics::isoWeek('2027-01-01'));
        $this->assertSame('2027-01', ShiftMetrics::isoWeek('2027-01-04'));
        $this->assertSame('2026-01', ShiftMetrics::isoWeek('2025-12-29'));
    }

    public function testWorkedDaysAreSortedWithoutDuplicates(): void
    {
        $shifts = [['shift_date' => '2026-12-05'], ['shift_date' => '2026-12-04'], ['shift_date' => '2026-12-05']];

        $this->assertSame(['2026-12-04', '2026-12-05'], ShiftMetrics::workedDays($shifts));
    }

    public function testPlannedMinutesNeverNegativeAndIgnoreTheOverride(): void
    {
        $this->assertSame(420, ShiftMetrics::plannedMinutes(['duration_minutes' => 480, 'pause_minutes' => 60, 'net_minutes_override' => 100]));
        $this->assertSame(0, ShiftMetrics::plannedMinutes(['duration_minutes' => 30, 'pause_minutes' => 60]));
    }

    public function testAbsenceDaysIncludeBothEnds(): void
    {
        $this->assertSame(1, ShiftMetrics::absenceDays(['start_date' => '2026-12-24', 'end_date' => '2026-12-24']));
        $this->assertSame(3, ShiftMetrics::absenceDays(['start_date' => '2026-12-30', 'end_date' => '2027-01-01']));
    }

    public function testScoresWithoutAnyShift(): void
    {
        $this->assertSame(0, ShiftMetrics::modificationRate([]));
        $this->assertSame(
            ['equityScore' => 100.0, 'efficiencyScore' => 100, 'stabilityScore' => 100.0],
            ShiftMetrics::scores(0.0, 0, 0, 0)
        );
    }
}
