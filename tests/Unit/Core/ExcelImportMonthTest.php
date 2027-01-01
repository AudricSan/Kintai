<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\Services\ExcelShiftImport\ExcelShiftImportService;
use kintai\Core\Services\ExcelShiftImport\Phase1\BorderDetector;
use kintai\Core\Services\ExcelShiftImport\Phase1\ColumnTimeCalculator;
use kintai\Core\Services\ExcelShiftImport\Phase1\VisualDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Mois cible de l'import Excel : nom du fichier, estimation, dates des cellules. */
final class ExcelImportMonthTest extends TestCase
{
    #[DataProvider('fileNames')]
    public function testMonthFromFileName(string $name, ?array $expected): void
    {
        $this->assertSame($expected, ExcelShiftImportService::monthFromFileName($name));
    }

    public static function fileNames(): array
    {
        return [
            'pleine largeur'          => ['２０２７０１ (1).xlsx', ['year' => 2027, 'month' => 1]],
            'ascii'                   => ['202701.xlsx', ['year' => 2027, 'month' => 1]],
            'nengetsu'                => ['2027年1月.xlsx', ['year' => 2027, 'month' => 1]],
            'nengetsu pleine largeur' => ['２０２７年１２月.xlsx', ['year' => 2027, 'month' => 12]],
            'quatre chiffres'         => ['コピーs-m2612.xlsx', null],
            'quatre chiffres bis'     => ['hi-2611.xlsx', null],
            'mois invalide'           => ['202713.xlsx', null],
            'sans date'               => ['planning.xlsx', null],
        ];
    }

    public function testEstimateMonthPicksNextYearForJanuaryInDecember(): void
    {
        $now = new \DateTimeImmutable('2026-12-31');
        $this->assertSame(['year' => 2027, 'month' => 1], ExcelShiftImportService::estimateMonth([1 => 30, 12 => 5], $now));
        $this->assertSame(['year' => 2026, 'month' => 12], ExcelShiftImportService::estimateMonth([12 => 30], $now));
    }

    public function testEstimateMonthWithoutUsableDate(): void
    {
        $this->assertSame(['year' => 2027, 'month' => 1], ExcelShiftImportService::estimateMonth([], new \DateTimeImmutable('2026-12-31')));
        $this->assertSame(['year' => 2026, 'month' => 12], ExcelShiftImportService::estimateMonth([], new \DateTimeImmutable('2026-12-10')));
    }

    public function testHasDoubt(): void
    {
        $full = static fn(int $y, int $m): array => ['y' => $y, 'm' => $m, 'd' => 5];
        $this->assertFalse(ExcelShiftImportService::hasDoubt([$full(2026, 12), $full(2027, 1), $full(2027, 2)], 2027, 1));
        $this->assertTrue(ExcelShiftImportService::hasDoubt([['y' => null, 'm' => null, 'd' => 3]], 2027, 1), 'jour seul');
        $this->assertTrue(ExcelShiftImportService::hasDoubt([$full(2026, 1)], 2027, 1), 'année corrigée');
        $this->assertTrue(ExcelShiftImportService::hasDoubt([$full(2027, 1), $full(2027, 6)], 2027, 1), 'mois non voisin');
        $this->assertTrue(ExcelShiftImportService::hasDoubt([null], 2027, 1), 'illisible');
    }

    #[DataProvider('cells')]
    public function testToIsoDate(string $raw, int $year, int $month, string $expected): void
    {
        $detector = new VisualDetector(new ColumnTimeCalculator(ExcelShiftImportService::DEFAULTS), new BorderDetector(), []);
        $m = new \ReflectionMethod($detector, 'toIsoDate');

        $this->assertSame($expected, $m->invoke($detector, $raw, $year, $month));
    }

    public static function cells(): array
    {
        return [
            'mois précédent'          => ['2026-12-27', 2027, 1, '2026-12-27'],
            'année erronée'           => ['2026-01-03', 2027, 1, '2027-01-03'],
            'mois suivant'            => ['2027-02-01', 2027, 1, '2027-02-01'],
            'janvier, cible décembre' => ['2027-01-02', 2026, 12, '2027-01-02'],
            'mois lointain forcé'     => ['2026-07-15', 2027, 1, '2027-01-15'],
            'jour seul (série 3)'     => ['3', 2027, 1, '2027-01-03'],
            'jour seul texte'         => ['3日', 2027, 1, '2027-01-03'],
            'mois et jour'            => ['12月27日', 2027, 1, '2026-12-27'],
        ];
    }
}
