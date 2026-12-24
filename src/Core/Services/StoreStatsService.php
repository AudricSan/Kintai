<?php

declare(strict_types=1);

namespace kintai\Core\Services;

use kintai\Core\Extension\Sales;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;
use kintai\Core\Services\StoreStats\EmployeeStoreStats;
use kintai\Core\Services\StoreStats\PayslipCalculator;
use kintai\Core\Services\StoreStats\StorePeriodStats;
use kintai\Core\Services\StoreStats\StoreProfitability;
use kintai\Core\Services\StoreStats\StoreStatsSource;

/** Point d'entrée des statistiques de magasin : les calculs sont dans Services/StoreStats/, un sujet par classe. */
final class StoreStatsService implements StoreStatsServiceInterface
{
    /**
     * Résultats de storeStats() et costByMonth() déjà calculés pendant cette requête. Le tableau de bord demande les
     * mêmes statistiques à plusieurs widgets ; le service est un singleton de requête (AppServiceProvider), ce cache
     * ne survit donc jamais à la requête.
     *
     * @var array<string, array>
     */
    private array $cache = [];

    private readonly StorePeriodStats $periodStats;
    private readonly StoreProfitability $profitability;
    private readonly EmployeeStoreStats $employees;
    private readonly PayslipCalculator $payslips;

    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        ShiftRepositoryInterface $shifts,
        ShiftTypeRepositoryInterface $shiftTypes,
        StoreUserRepositoryInterface $storeUsers,
        UserShiftTypeRateRepositoryInterface $userRates,
        UserRepositoryInterface $users,
        RoleAssignmentSyncService $roleSync,
        // Ventes journalières (contrat 1.14) ; sans elles (tests), celles de la requête courante.
        ?Sales $sales = null,
    ) {
        $source = new StoreStatsSource($shifts, $shiftTypes, $storeUsers, $userRates, $users);

        $this->periodStats   = new StorePeriodStats($source);
        $this->profitability = new StoreProfitability($source, $sales);
        $this->employees     = new EmployeeStoreStats($source, $roleSync);
        $this->payslips      = new PayslipCalculator($source, $stores, $storeUsers);
    }

    public function storeStats(int $storeId, int $period, int $minShiftMin = 0, int $maxShiftMin = 0): array
    {
        return $this->cache["{$storeId}:{$period}:{$minShiftMin}:{$maxShiftMin}:" . date('Y-m-d')]
            ??= $this->periodStats->compute($storeId, $period, $minShiftMin, $maxShiftMin);
    }

    public function costByMonth(int $storeId, int $period): array
    {
        return $this->cache["cost:{$storeId}:{$period}:" . date('Y-m-d')]
            ??= $this->periodStats->costByMonth($storeId, $period);
    }

    public function storeStatsExportData(int $storeId, int $period): array
    {
        return $this->periodStats->export($storeId, $period);
    }

    public function storeProfitability(int $storeId, string $from, string $to): array
    {
        return $this->profitability->compute($storeId, $from, $to);
    }

    public function employeeStats(int $storeId, int $userId, int $period): array
    {
        return $this->employees->one($storeId, $userId, $period);
    }

    public function employeeReport(int $storeId, int $period): array
    {
        return $this->employees->report($storeId, $period);
    }

    public function buildPayslipData(int $storeId, int $userId, string $from, string $to): array
    {
        return $this->payslips->compute($storeId, $userId, $from, $to);
    }

    public function multiStoreComparison(array $storeIds, int $period): array
    {
        $rows = [];
        foreach ($storeIds as $storeId) {
            try {
                $stats = $this->storeStats($storeId, $period);
            } catch (\Throwable) {
                continue;
            }
            $store = $this->stores->findById($storeId);
            $rows[] = [
                'store_id'              => $storeId,
                'store_name'            => $store['name'] ?? ('#' . $storeId),
                'currency'              => $store['currency'] ?? 'EUR',
                'currency_symbol_style' => store_currency_style($store),
                'total_shifts'          => $stats['n'] ?? 0,
                'total_hours'           => $stats['totalNetHours'] ?? 0,
                'avg_hourly'            => $stats['avgCostPerHour'] ?? 0,
                'total_cost'            => $stats['totalCost'] ?? 0,
                'employee_count'        => count($stats['memberIds'] ?? []),
                'stability'             => $stats['stabilityScore'] ?? null,
                'efficiency'            => $stats['efficiencyScore'] ?? null,
                'equity'                => $stats['equityScore'] ?? null,
            ];
        }
        return $rows;
    }
}
