<?php

declare(strict_types=1);

namespace kintai\Core\Services\StoreStats;

use kintai\Core\Extension\Absences;
use kintai\Core\Services\ShiftWageCalculator;

/** Statistiques d'un magasin sur les N derniers jours : page de statistiques, son export, et coût par mois. */
final class StorePeriodStats
{
    /** Repos minimal entre deux shifts, en secondes. */
    private const MIN_REST = 11 * 3600;

    public function __construct(private readonly StoreStatsSource $source) {}

    /**
     * Même calcul que le costByMonth de compute() (mêmes shifts, même ordre, mêmes taux), sans le reste : la vue
     * financière du tableau de bord n'utilise que ce chiffre.
     *
     * @return array<string, float>
     */
    public function costByMonth(int $storeId, int $period): array
    {
        $shifts = $this->source->shiftsBetween($storeId, date('Y-m-d', strtotime("-{$period} days")), date('Y-m-d'));
        $rates  = $this->source->ratesByUser($this->source->memberIds($storeId));

        return self::monthly($shifts, self::amounts(self::wages($shifts, $this->source->typesOf($storeId), $rates)));
    }

    public function compute(int $storeId, int $period, int $minShiftMin, int $maxShiftMin): array
    {
        $since     = date('Y-m-d', strtotime("-{$period} days"));
        $today     = date('Y-m-d');
        $prevSince = date('Y-m-d', strtotime("-{$period} days", strtotime($since)));

        // Une seule lecture pour la période et la précédente, qui sert aux comparaisons (delta()).
        $window     = $this->source->shiftsBetween($storeId, $prevSince, $today);
        $shifts     = StoreStatsSource::within($window, $since, $today);
        $prevShifts = StoreStatsSource::within($window, $prevSince, date('Y-m-d', strtotime($since . ' -1 day')));

        $memberIds = $this->source->memberIds($storeId);
        $types     = $this->source->typesOf($storeId);
        $wages     = self::wages($shifts, $types, $this->source->ratesByUser($memberIds));

        $shiftsByUser = self::chronologicalByUser($shifts);
        $hoursByUser  = ShiftMetrics::sumBy($shifts, self::userOf(...), self::plannedHours(...));
        $netHours     = array_sum(array_map(ShiftMetrics::plannedMinutes(...), $shifts)) / 60;
        $grossHours   = array_sum(self::durations($shifts)) / 60;
        $gini         = ShiftMetrics::gini(array_values($hoursByUser));
        $changes      = self::changes($shifts);
        $fatigue      = self::fatigue($shiftsByUser);

        return [
            'since'     => $since,
            'today'     => $today,
            'period'    => $period,
            'n'         => count($shifts),
            'usersMap'  => $this->source->usersById(),
            'memberIds' => $memberIds,
            ...self::volume($shifts, $shiftsByUser, $minShiftMin, $maxShiftMin),
            'totalNetHours'   => round($netHours, 1),
            'totalGrossHours' => round($grossHours, 1),
            ...self::hourlyPresence($shifts),
            ...self::hoursDistribution($hoursByUser, $gini),
            'hoursByType' => self::descending(ShiftMetrics::sumBy($shifts, self::typeLabel($types), self::plannedHours(...))),
            ...$changes,
            ...self::absences($storeId, $since, $period, count($memberIds)),
            ...self::costs($shifts, $wages, $types, $netHours),
            ...self::weekly($shifts, $wages),
            ...$fatigue,
            ...ShiftMetrics::scores($gini, $netHours, $grossHours, $changes['modRate']),
            'burnoutRisk' => self::burnoutRisk($fatigue['maxConsecDays'], $fatigue['shortRestCount'], $hoursByUser),
            'delta'       => self::delta($shifts, $prevShifts, $netHours, $changes['modRate']),
        ];
    }

    /**
     * Données de l'export : toutes les heures sont payées (net_minutes_override compris). compute(), lui, mélange les
     * deux : heures prévues pour le total, les employés, les types et l'évolution ; heures payées par mois, par jour
     * de la semaine et par semaine.
     */
    public function export(int $storeId, int $period): array
    {
        $since  = date('Y-m-d', strtotime("-{$period} days"));
        $today  = date('Y-m-d');
        $shifts = StoreStatsSource::within($this->source->shiftHistory($storeId), $since, $today);
        $n      = count($shifts);

        $memberIds = $this->source->memberIds($storeId);
        $types     = $this->source->typesOf($storeId);
        $wages     = self::wages($shifts, $types, $this->source->ratesByUser($memberIds));
        $hours     = self::paidHours($wages);
        $amounts   = self::amounts($wages);

        $durations   = self::durations($shifts);
        $grossHours  = array_sum($durations) / 60;
        $netHours    = 0.0;
        foreach ($wages as $wage) {
            $netHours += $wage['net_minutes'] / 60;
        }
        $hoursByUser = self::descending(ShiftMetrics::sumBy($shifts, self::userOf(...), $hours));
        $modRate     = ShiftMetrics::modificationRate($shifts);

        return [
            'since'           => $since,
            'today'           => $today,
            'period'          => $period,
            'n'               => $n,
            'usersMap'        => $this->source->usersById(),
            'memberIds'       => $memberIds,
            'avgDuration'     => $n ? array_sum($durations) / $n / 60 : 0,
            'totalNetHours'   => $netHours,
            'totalGrossHours' => $grossHours,
            'activeDays'      => count(ShiftMetrics::workedDays($shifts)),
            'hoursByUser'     => $hoursByUser,
            'costByUser'      => ShiftMetrics::sumBy($shifts, self::userOf(...), $amounts),
            'hoursByType'     => self::descending(ShiftMetrics::sumBy($shifts, self::typeLabel($types), $hours)),
            'hoursByMonth'    => self::monthly($shifts, $hours),
            'costByMonth'     => self::monthly($shifts, $amounts),
            'hoursByWeek'     => self::byWeek($shifts, $hours),
            'modRate'         => $modRate,
            ...ShiftMetrics::scores(ShiftMetrics::gini(array_values($hoursByUser)), $netHours, $grossHours, $modRate),
        ];
    }

    /** Durées, ouvertures et fermetures, temps entre deux shifts. */
    private static function volume(array $shifts, array $shiftsByUser, int $minShiftMin, int $maxShiftMin): array
    {
        $n         = count($shifts);
        $employees = count($shiftsByUser);
        $durations = self::durations($shifts);
        $count     = static fn(\Closure $test): int => count(array_filter($durations, $test));
        $opening   = count(array_filter($shifts, static fn(array $s): bool => $s['start_time'] < '12:00:00'));
        $days      = array_sum(array_map(static fn(array $own): int => count(ShiftMetrics::workedDays($own)), $shiftsByUser));

        $gaps = [];
        foreach ($shiftsByUser as $own) {
            for ($i = 1; $i < count($own); $i++) {
                $gap = strtotime($own[$i]['starts_at']) - strtotime($own[$i - 1]['ends_at']);
                if ($gap > 0) {
                    $gaps[] = $gap / 3600;
                }
            }
        }

        return [
            'avgDuration'          => round($n ? array_sum($durations) / $n / 60 : 0, 2),
            'distShort'            => $count(static fn(int $d): bool => $d < 240),
            'distMedium'           => $count(static fn(int $d): bool => $d >= 240 && $d <= 480),
            'distLong'             => $count(static fn(int $d): bool => $d > 480),
            'avgShiftsPerEmployee' => round($employees ? $n / $employees : 0, 1),
            'avgDaysPerEmployee'   => round($employees ? $days / $employees : 0, 1),
            'openingShifts'        => $opening,
            'closingShifts'        => $n - $opening,
            'shortRateShifts'      => $minShiftMin > 0 ? $count(static fn(int $d): bool => $d < $minShiftMin) : null,
            'longRateShifts'       => $maxShiftMin > 0 ? $count(static fn(int $d): bool => $d > $maxShiftMin) : null,
            'avgTimeBetweenShifts' => $gaps ? round(array_sum($gaps) / count($gaps), 1) : null,
        ];
    }

    /** Nombre de shifts en cours à chaque heure de la journée. */
    private static function hourlyPresence(array $shifts): array
    {
        $bySlot = array_fill(0, 24, 0);
        foreach ($shifts as $s) {
            $start = (int) substr($s['start_time'], 0, 2);
            $end   = (int) substr($s['end_time'], 0, 2);
            if (!(bool) $s['cross_midnight']) {
                for ($h = $start; $h < $end; $h++) {
                    $bySlot[$h]++;
                }
            } else {
                for ($h = $start; $h < 24; $h++) {
                    $bySlot[$h]++;
                }
                for ($h = 0; $h < $end; $h++) {
                    $bySlot[$h]++;
                }
            }
        }
        $activeDays = count(ShiftMetrics::workedDays($shifts));

        return [
            'avgEmpPerHour' => round($activeDays > 0 ? array_sum($bySlot) / $activeDays / 24 : 0, 2),
            'hoursBySlot'   => $bySlot,
            'activeDays'    => $activeDays,
        ];
    }

    /** Répartition des heures entre employés. */
    private static function hoursDistribution(array $hoursByUser, float $gini): array
    {
        $hours    = array_values($hoursByUser);
        $n        = count($hours);
        $mean     = $n ? array_sum($hours) / $n : 0;
        $variance = $n > 1 ? array_sum(array_map(static fn($h) => ($h - $mean) ** 2, $hours)) / $n : 0;

        $sorted = self::descending($hoursByUser);
        $total  = array_sum($sorted);
        $top    = array_slice($sorted, 0, max(1, (int) ceil($n * 0.2)));

        return [
            'hoursByUser' => $sorted,
            'meanHours'   => round($mean, 1),
            'stdDev'      => round(sqrt($variance), 1),
            'gini'        => round($gini, 3),
            'top20ratio'  => $total > 0 ? round(array_sum($top) / $total * 100, 1) : 0,
        ];
    }

    /** Shifts modifiés après leur création, et par qui ils ont été créés. */
    private static function changes(array $shifts): array
    {
        $modified = array_filter($shifts, static fn(array $s): bool => !empty($s['updated_at']));
        $creator  = static fn(array $s): int => (int) ($s['created_by'] ?? 0);
        $one      = static fn(): int => 1;

        $delays = [];
        $byDow  = array_fill(1, 7, 0);
        foreach ($modified as $s) {
            $delay = strtotime($s['updated_at']) - strtotime($s['created_at']);
            if ($delay > 0) {
                $delays[] = $delay / 3600;
            }
            $byDow[(int) date('N', strtotime($s['updated_at']))]++;
        }

        return [
            'modRate'                => ShiftMetrics::modificationRate($shifts),
            'avgModDelay'            => $delays ? round(array_sum($delays) / count($delays), 1) : null,
            'modByDow'               => $byDow,
            'shiftsCreatedByManager' => self::descending(ShiftMetrics::sumBy($shifts, $creator, $one)),
            'modByManager'           => self::descending(ShiftMetrics::sumBy($modified, $creator, $one)),
        ];
    }

    /** Congés commencés pendant la période. */
    private static function absences(int $storeId, string $since, int $period, int $members): array
    {
        $byStatus     = ['pending' => 0, 'approved' => 0, 'refused' => 0, 'cancelled' => 0];
        $byType       = [];
        $byUser       = [];
        $approvedDays = 0;
        foreach (Absences::current()->forStore($storeId) as $t) {
            if (($t['start_date'] ?? '') < $since) {
                continue;
            }
            $status = $t['status'] ?? 'pending';
            $type   = $t['type'] ?? 'other';
            $userId = (int) $t['user_id'];
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            $byType[$type]     = ($byType[$type] ?? 0) + 1;
            $byUser[$userId]   = ($byUser[$userId] ?? 0) + 1;
            if ($status === 'approved') {
                $approvedDays += ShiftMetrics::absenceDays($t);
            }
        }

        return [
            'timeoffsByStatus' => $byStatus,
            'timeoffsByType'   => $byType,
            'timeoffsByUser'   => $byUser,
            'absRate'          => $members > 0 && $period > 0 ? round($approvedDays / ($members * $period) * 100, 2) : 0,
            'approvedDays'     => $approvedDays,
        ];
    }

    private static function costs(array $shifts, array $wages, array $types, int|float $netHours): array
    {
        $n       = count($shifts);
        $total   = array_sum(array_column($wages, 'amount'));
        $amounts = self::amounts($wages);

        return [
            'totalCost'       => round($total, 2),
            'avgCostPerShift' => $n ? round($total / $n, 2) : 0,
            'avgCostPerHour'  => $netHours > 0 ? round($total / $netHours, 2) : 0,
            'costByType'      => self::descending(ShiftMetrics::sumBy($shifts, self::typeLabel($types), $amounts)),
            'costByUser'      => ShiftMetrics::sumBy($shifts, self::userOf(...), $amounts),
            'costByMonth'     => self::monthly($shifts, $amounts),
            'hoursByMonth'    => self::monthly($shifts, self::paidHours($wages)),
        ];
    }

    /** Heures, shifts et coût par jour de la semaine (1 = lundi), heures par semaine. */
    private static function weekly(array $shifts, array $wages): array
    {
        $hoursByDow  = array_fill(1, 7, 0.0);
        $shiftsByDow = array_fill(1, 7, 0);
        $costByDow   = array_fill(1, 7, 0.0);
        foreach ($shifts as $i => $s) {
            $dow = (int) date('N', strtotime($s['shift_date']));
            $hoursByDow[$dow] += $wages[$i]['net_minutes'] / 60;
            $shiftsByDow[$dow]++;
            $costByDow[$dow] += $wages[$i]['amount'];
        }

        return [
            'hoursByDow'  => $hoursByDow,
            'shiftsByDow' => $shiftsByDow,
            'costByDow'   => $costByDow,
            'hoursByWeek' => self::byWeek($shifts, self::paidHours($wages)),
            'dowLabels'   => ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'],
        ];
    }

    /** Chevauchements, repos trop courts et suites de jours travaillés. */
    private static function fatigue(array $shiftsByUser): array
    {
        $conflicts = 0;
        $shortRest = 0;
        $longest   = 0;
        $series    = [];
        foreach ($shiftsByUser as $own) {
            for ($i = 1; $i < count($own); $i++) {
                $rest = strtotime($own[$i]['starts_at']) - strtotime($own[$i - 1]['ends_at']);
                if ($rest < 0) {
                    $conflicts++;
                } elseif ($rest < self::MIN_REST) {
                    $shortRest++;
                }
            }
            foreach (ShiftMetrics::consecutiveRuns(ShiftMetrics::workedDays($own)) as $run) {
                $longest = max($longest, $run);
                if ($run > 1) {
                    $series[] = $run;
                }
            }
        }

        return [
            'conflictsCount' => $conflicts,
            'maxConsecDays'  => $longest,
            'avgConsecDays'  => $series ? round(array_sum($series) / count($series), 1) : 0,
            'shortRestCount' => $shortRest,
        ];
    }

    /** Risque d'épuisement de 0 à 100 : jours d'affilée, repos courts, employé le plus chargé. */
    private static function burnoutRisk(int $maxConsecDays, int $shortRestCount, array $hoursByUser): int
    {
        $maxHours = $hoursByUser ? max($hoursByUser) : 0;
        $risk     = match (true) {
            $maxConsecDays > 6 => 30,
            $maxConsecDays > 4 => 15,
            default            => 0,
        };
        $risk += min(30, $shortRestCount * 5);
        $risk += match (true) {
            $maxHours > 50 => 20,
            $maxHours > 40 => 10,
            default        => 0,
        };

        return min(100, $risk);
    }

    /** Évolution par rapport à la période précédente (null = pas de point de comparaison). */
    private static function delta(array $shifts, array $prevShifts, int|float $netHours, int|float $modRate): array
    {
        $prevN       = count($prevShifts);
        $prevHours   = array_sum(array_map(self::plannedHours(...), $prevShifts));
        $prevModRate = ShiftMetrics::modificationRate($prevShifts);

        return [
            'n'             => $prevN > 0 ? round((count($shifts) - $prevN) / $prevN * 100, 1) : null,
            'totalNetHours' => $prevHours > 0 ? round(($netHours - $prevHours) / $prevHours * 100, 1) : null,
            'modRate'       => $prevModRate > 0 ? round($modRate - $prevModRate, 1) : null,
        ];
    }

    /** @return array<int, list<array>> shifts de chaque employé, par heure de début (0 = sans employé) */
    private static function chronologicalByUser(array $shifts): array
    {
        $byUser = [];
        foreach ($shifts as $s) {
            $byUser[self::userOf($s)][] = $s;
        }
        foreach ($byUser as &$own) {
            usort($own, static fn(array $a, array $b): int => strcmp($a['starts_at'], $b['starts_at']));
        }

        return $byUser;
    }

    /** @return list<array> salaire de chaque shift, dans le même ordre */
    private static function wages(array $shifts, array $types, array $ratesByUser): array
    {
        $calculator = new ShiftWageCalculator();

        return array_map(
            static fn(array $s): array => $calculator->costOf($s, $types, $ratesByUser[self::userOf($s)] ?? []),
            $shifts
        );
    }

    /** @return \Closure(array, int): float */
    private static function amounts(array $wages): \Closure
    {
        return static fn(array $s, int $i): float => $wages[$i]['amount'];
    }

    /** @return \Closure(array, int): (int|float) */
    private static function paidHours(array $wages): \Closure
    {
        return static fn(array $s, int $i): int|float => $wages[$i]['net_minutes'] / 60;
    }

    private static function plannedHours(array $shift): int|float
    {
        return ShiftMetrics::plannedMinutes($shift) / 60;
    }

    private static function userOf(array $shift): int
    {
        return (int) $shift['user_id'];
    }

    /** @return \Closure(array): string */
    private static function typeLabel(array $types): \Closure
    {
        return static function (array $s) use ($types): string {
            $id = $s['shift_type_id'] ?? null;

            return $id && isset($types[$id]) ? (string) $types[$id]['name'] : 'Non défini';
        };
    }

    /** @return list<int> */
    private static function durations(array $shifts): array
    {
        return array_map(static fn(array $s): int => (int) $s['duration_minutes'], $shifts);
    }

    /** @return array<string, int|float> « YYYY-MM » => somme */
    private static function monthly(array $shifts, \Closure $value): array
    {
        $sums = ShiftMetrics::sumBy($shifts, static fn(array $s): string => substr($s['shift_date'], 0, 7), $value);
        ksort($sums);

        return $sums;
    }

    /** @return array<string, int|float> « année-semaine » => somme */
    private static function byWeek(array $shifts, \Closure $value): array
    {
        $sums = ShiftMetrics::sumBy($shifts, static fn(array $s): string => date('Y-W', strtotime($s['shift_date'])), $value);
        ksort($sums);

        return $sums;
    }

    private static function descending(array $sums): array
    {
        arsort($sums);

        return $sums;
    }
}
