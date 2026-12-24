<?php

declare(strict_types=1);

namespace kintai\Core\Services\StoreStats;

use kintai\Core\Extension\Sales;
use kintai\Core\Services\ShiftWageCalculator;

/** Rentabilité d'un magasin : ventes du jour rapprochées du coût du personnel, saisi et calculé. */
final class StoreProfitability
{
    public function __construct(
        private readonly StoreStatsSource $source,
        private readonly ?Sales $sales = null,
    ) {}

    public function compute(int $storeId, string $from, string $to): array
    {
        // Ventes déjà ramenées à des valeurs quotidiennes, même quand le magasin saisit ses rapports en cumulé.
        $reports = ($this->sales ?? Sales::current())->dailySales($storeId, $from, $to);
        $rows    = self::rows($reports, $this->payrollByDate($storeId, $from, $to));

        $sales     = array_sum(array_column($rows, 'sales'));
        $laborMnl  = array_sum(array_column($rows, 'labor_mnl'));
        $laborCalc = array_sum(array_column($rows, 'labor_calc'));
        $customers = array_sum(array_column($rows, 'customers'));

        return [
            'rows'           => $rows,
            'totalSales'     => round($sales, 2),
            'totalLaborMnl'  => round($laborMnl, 2),
            'totalLaborCalc' => round($laborCalc, 2),
            'totalCustomers' => $customers,
            'avgLaborPct'    => $sales > 0 ? round($laborMnl / $sales * 100, 1) : null,
            'revPerCust'     => $customers > 0 ? round($sales / $customers, 2) : null,
            'variance'       => round($laborMnl - $laborCalc, 2),
            'reportCount'    => count(array_filter($rows, static fn(array $row): bool => $row['sales'] > 0)),
            ...self::monthly($rows),
            'salesByDay'     => array_column($rows, 'sales', 'date'),
            'lcPctByDay'     => array_column($rows, 'lc_pct', 'date'),
        ];
    }

    /** @return array<string, array{cost: float, hours: float}> */
    private function payrollByDate(int $storeId, string $from, string $to): array
    {
        $shifts     = StoreStatsSource::within($this->source->shiftHistory($storeId), $from, $to);
        $types      = $this->source->typesOf($storeId);
        $rates      = $this->source->ratesByUser($this->source->memberIds($storeId));
        $calculator = new ShiftWageCalculator();

        $byDate = [];
        foreach ($shifts as $s) {
            $wage = $calculator->costOf($s, $types, $rates[(int) $s['user_id']] ?? []);
            $byDate[$s['shift_date']] ??= ['cost' => 0.0, 'hours' => 0.0];
            $byDate[$s['shift_date']]['cost']  += $wage['amount'];
            $byDate[$s['shift_date']]['hours'] += $wage['net_minutes'] / 60;
        }

        return $byDate;
    }

    /** @return list<array<string, mixed>> une ligne par jour de vente */
    private static function rows(array $reports, array $payrollByDate): array
    {
        $rows = [];
        foreach ($reports as $r) {
            $date      = $r['report_date'];
            $sales     = (float) $r['sales_total'];
            $labor     = (float) $r['labor_cost'];
            $calc      = $payrollByDate[$date]['cost'] ?? 0.0;
            $customers = (int) $r['customer_count'];

            $rows[] = [
                'date'         => $date,
                'status'       => $r['status'] ?? 'draft',
                'sales'        => $sales,
                'labor_mnl'    => $labor,
                'labor_calc'   => $calc,
                'hours'        => round($payrollByDate[$date]['hours'] ?? 0.0, 1),
                'customers'    => $customers,
                'rev_per_cust' => $customers > 0 ? round($sales / $customers, 2) : null,
                'lc_pct'       => $sales > 0 ? round($labor / $sales * 100, 1) : null,
                'lc_pct_calc'  => $sales > 0 ? round($calc / $sales * 100, 1) : null,
                'variance'     => round($labor - $calc, 2),
            ];
        }

        return $rows;
    }

    private static function monthly(array $rows): array
    {
        $sales = $laborMnl = $laborCalc = $laborPct = $customers = [];
        foreach ($rows as $row) {
            $month = substr($row['date'], 0, 7);
            $sales[$month]     = ($sales[$month] ?? 0.0) + $row['sales'];
            $laborMnl[$month]  = ($laborMnl[$month] ?? 0.0) + $row['labor_mnl'];
            $laborCalc[$month] = ($laborCalc[$month] ?? 0.0) + $row['labor_calc'];
            $customers[$month] = ($customers[$month] ?? 0) + $row['customers'];
            if ($sales[$month] > 0) {
                $laborPct[$month] = round($laborMnl[$month] / $sales[$month] * 100, 1);
            }
        }
        ksort($sales);
        ksort($laborMnl);
        ksort($laborCalc);
        ksort($laborPct);
        ksort($customers);

        return [
            'salesByMonth'     => $sales,
            'laborMnlByMonth'  => $laborMnl,
            'laborCalcByMonth' => $laborCalc,
            'lcPctByMonth'     => $laborPct,
            'customersByMonth' => $customers,
        ];
    }
}
