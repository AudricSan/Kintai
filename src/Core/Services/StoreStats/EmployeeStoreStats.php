<?php

declare(strict_types=1);

namespace kintai\Core\Services\StoreStats;

use kintai\Core\Extension\Absences;
use kintai\Core\Extension\Swaps;
use kintai\Core\Services\RoleAssignmentSyncService;
use kintai\Core\Services\ShiftWageCalculator;

/** Statistiques des employés d'un magasin : fiche d'un employé et rapport de toute l'équipe. */
final class EmployeeStoreStats
{
    private const RECENT_SHIFTS = 15;

    public function __construct(
        private readonly StoreStatsSource $source,
        private readonly RoleAssignmentSyncService $roleSync,
    ) {}

    public function one(int $storeId, int $userId, int $period): array
    {
        $since = date('Y-m-d', strtotime("-{$period} days"));
        $today = date('Y-m-d');

        $history = array_values(array_filter(
            $this->source->shiftHistory($storeId),
            static fn(array $s): bool => (int) $s['user_id'] === $userId
        ));
        $shifts = StoreStatsSource::within($history, $since, $today);
        $types  = $this->source->typesOf($storeId);
        $work   = self::workload($shifts, $types, $this->source->ratesOf($userId));

        return [
            'since'         => $since,
            'today'         => $today,
            'period'        => $period,
            'storeTypesMap' => $types,
            'totalShifts'   => count($shifts),
            'grossHours'    => round($work['gross_minutes'] / 60, 1),
            'netHours'      => round($work['net_minutes'] / 60, 1),
            'cost'          => round($work['cost'], 2),
            'anyRate'       => $work['has_rate'],
            'workDays'      => $work['work_days'],
            'absDays'       => self::approvedDaysByUser($storeId, $since)[$userId] ?? 0,
            'maxConsec'     => $work['max_consec'],
            'swapCount'     => count(array_filter(
                self::swapsSince($storeId, $since),
                static fn(array $sw): bool => (int) ($sw['requester_id'] ?? 0) === $userId
                    || (int) ($sw['target_user_id'] ?? 0) === $userId
            )),
            'monthlyHours'  => self::lastTwelveMonths(
                StoreStatsSource::within($history, date('Y-m-d', strtotime('-365 days')), $today)
            ),
            'typeHours'     => self::hoursByType($shifts, $types),
            'dowChart'      => self::hoursByWeekday($shifts),
            'recentShifts'  => array_slice(
                array_reverse(array_filter($history, static fn(array $s): bool => $s['shift_date'] <= $today)),
                0,
                self::RECENT_SHIFTS
            ),
        ];
    }

    public function report(int $storeId, int $period): array
    {
        $since = date('Y-m-d', strtotime("-{$period} days"));
        $today = date('Y-m-d');

        $shiftsByUser = [];
        foreach (StoreStatsSource::within($this->source->shiftHistory($storeId), $since, $today) as $s) {
            $shiftsByUser[(int) $s['user_id']][] = $s;
        }

        $members   = $this->source->members($storeId);
        $memberIds = StoreStatsSource::idsOf($members);
        $types     = $this->source->typesOf($storeId);
        $rates     = $this->source->ratesByUser($memberIds);
        $absences  = self::approvedDaysByUser($storeId, $since);
        $swaps     = self::swapsByMember(self::swapsSince($storeId, $since), $memberIds);

        $stats = [];
        foreach ($memberIds as $userId) {
            $shifts = $shiftsByUser[$userId] ?? [];
            $work   = self::workload($shifts, $types, $rates[$userId] ?? []);
            $stats[$userId] = [
                'shifts'      => count($shifts),
                'gross_hours' => round($work['gross_minutes'] / 60, 1),
                'net_hours'   => round($work['net_minutes'] / 60, 1),
                'cost'        => round($work['cost'], 2),
                'work_days'   => $work['work_days'],
                'abs_days'    => $absences[$userId] ?? 0,
                'swaps'       => $swaps[$userId] ?? 0,
                'max_consec'  => $work['max_consec'],
                'has_rate'    => $work['has_rate'] || isset($rates[$userId]),
            ];
        }
        uasort($stats, static fn(array $a, array $b): int => $b['net_hours'] <=> $a['net_hours']);

        // Totaux des valeurs arrondies : ils correspondent à la somme des lignes affichées.
        $total = static fn(string $column): int|float => array_sum(array_column($stats, $column));

        return [
            'since'           => $since,
            'today'           => $today,
            'period'          => $period,
            'usersMap'        => $this->source->usersById(),
            'membersMap'      => $this->membersWithRole($storeId, $members),
            'memberIds'       => $memberIds,
            'employeeStats'   => $stats,
            'storeTypesMap'   => $types,
            'totalShifts'     => $total('shifts'),
            'totalNetHours'   => round($total('net_hours'), 1),
            'totalGrossHours' => round($total('gross_hours'), 1),
            'totalCost'       => round($total('cost'), 2),
            'totalAbsDays'    => $total('abs_days'),
            'activeCount'     => count(array_filter($stats, static fn(array $e): bool => $e['shifts'] > 0)),
            'anyHasRate'      => in_array(true, array_column($stats, 'has_rate'), true),
        ];
    }

    /** @return array<int, array> membres par identifiant d'utilisateur, avec leur rôle dans le magasin */
    private function membersWithRole(int $storeId, array $members): array
    {
        $roles = $this->roleSync->storeRoleMapForStore($storeId);
        $map   = [];
        foreach ($members as $m) {
            $userId = (int) $m['user_id'];
            $m['role_name']        = $roles[$userId]['name'] ?? '—';
            $m['role_is_managing'] = !empty($roles[$userId]['is_managing']);
            $map[$userId] = $m;
        }

        return $map;
    }

    /**
     * Heures payées, coût et rythme de travail d'un employé.
     *
     * @return array{gross_minutes: int, net_minutes: int, cost: float, has_rate: bool, work_days: int, max_consec: int}
     */
    private static function workload(array $shifts, array $types, array $rates): array
    {
        $calculator = new ShiftWageCalculator();
        $gross      = 0;
        $net        = 0;
        $cost       = 0.0;
        $hasRate    = false;
        foreach ($shifts as $s) {
            $wage     = $calculator->costOf($s, $types, $rates);
            $gross   += $wage['gross_minutes'];
            $net     += $wage['net_minutes'];
            $cost    += $wage['amount'];
            $hasRate  = $hasRate || $wage['rate'] > 0;
        }
        $days = ShiftMetrics::workedDays($shifts);

        return [
            'gross_minutes' => $gross,
            'net_minutes'   => $net,
            'cost'          => $cost,
            'has_rate'      => $hasRate,
            'work_days'     => count($days),
            'max_consec'    => max([0, ...ShiftMetrics::consecutiveRuns($days)]),
        ];
    }

    /** @return array<int, int> user_id => jours de congé approuvés, commencés depuis cette date */
    private static function approvedDaysByUser(int $storeId, string $since): array
    {
        $days = [];
        foreach (Absences::current()->forStore($storeId) as $t) {
            if (($t['status'] ?? '') !== 'approved' || ($t['start_date'] ?? '') < $since) {
                continue;
            }
            $userId = (int) ($t['user_id'] ?? 0);
            $days[$userId] = ($days[$userId] ?? 0) + ShiftMetrics::absenceDays($t);
        }

        return $days;
    }

    private static function swapsSince(int $storeId, string $since): array
    {
        return array_filter(
            Swaps::current()->forStore($storeId),
            static fn(array $sw): bool => ($sw['created_at'] ?? '') >= $since
        );
    }

    /** @return array<int, int> user_id => échanges demandés ou reçus ; un échange avec soi-même compte une fois */
    private static function swapsByMember(array $swaps, array $memberIds): array
    {
        $count = [];
        foreach ($swaps as $sw) {
            foreach (array_unique([(int) $sw['requester_id'], (int) $sw['target_user_id']]) as $userId) {
                if (in_array($userId, $memberIds, true)) {
                    $count[$userId] = ($count[$userId] ?? 0) + 1;
                }
            }
        }

        return $count;
    }

    /** @return array<string, float> heures prévues des 12 derniers mois, mois vides compris */
    private static function lastTwelveMonths(array $shifts): array
    {
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[date('Y-m', strtotime("-{$i} months"))] = 0.0;
        }
        foreach ($shifts as $s) {
            $month = substr($s['shift_date'], 0, 7);
            if (isset($months[$month])) {
                $months[$month] += ShiftMetrics::plannedMinutes($s) / 60;
            }
        }

        return $months;
    }

    /** @return array<string, float> heures prévues par type de shift, les plus nombreuses d'abord */
    private static function hoursByType(array $shifts, array $types): array
    {
        $hours = [];
        foreach ($shifts as $s) {
            $typeId = $s['shift_type_id'] ? (int) $s['shift_type_id'] : null;
            $label  = $typeId ? ($types[$typeId]['name'] ?? 'Type ' . $typeId) : 'Sans type';
            $hours[$label] = ($hours[$label] ?? 0.0) + ShiftMetrics::plannedMinutes($s) / 60;
        }
        arsort($hours);

        return $hours;
    }

    /** @return array<string, float> heures prévues par jour de la semaine, dimanche d'abord */
    private static function hoursByWeekday(array $shifts): array
    {
        $hours = array_fill(0, 7, 0.0);
        foreach ($shifts as $s) {
            $hours[(int) date('w', strtotime($s['shift_date']))] += ShiftMetrics::plannedMinutes($s) / 60;
        }

        return array_combine(['Dim', 'Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam'], $hours);
    }
}
