<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Services\MonthRange;
use PHPUnit\Framework\TestCase;

final class MonthRangeTest extends TestCase
{
    public function testTwelveMonthsFromTheLastDayOfDecember(): void
    {
        $this->assertSame([
            '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06',
            '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12',
        ], MonthRange::last('2026-12-31', 12));
    }

    public function testPreviousMonthIsNeverTheCurrentOne(): void
    {
        foreach (['2026-12-31' => '2026-11', '2027-03-29' => '2027-02', '2028-03-30' => '2028-02', '2027-01-31' => '2026-12'] as $today => $previous) {
            $this->assertSame([$previous, substr($today, 0, 7)], MonthRange::last($today, 2));
        }
    }
}
