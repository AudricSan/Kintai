<?php

declare(strict_types=1);

namespace kintai\Core\Services\StoreStats;

/** Calculs purs partagés par les statistiques de magasin : ni base de données, ni date du jour. */
final class ShiftMetrics
{
    /**
     * Minutes prévues au planning, pause déduite. Ne tient PAS compte de net_minutes_override : pour les heures
     * payées, utiliser le net_minutes de ShiftWageCalculator.
     */
    public static function plannedMinutes(array $shift): int
    {
        return max(0, (int) $shift['duration_minutes'] - (int) $shift['pause_minutes']);
    }

    /** @return list<string> jours travaillés, sans doublon, dans l'ordre */
    public static function workedDays(array $shifts): array
    {
        $days = array_values(array_unique(array_column($shifts, 'shift_date')));
        sort($days);

        return $days;
    }

    /**
     * Longueurs des suites de jours consécutifs.
     *
     * @param list<string> $days jours triés, sans doublon
     * @return list<int>
     */
    public static function consecutiveRuns(array $days): array
    {
        $runs = [];
        foreach ($days as $i => $day) {
            // Arrondi : un jour de changement d'heure dure 23 ou 25 heures.
            if ($i > 0 && (int) round((strtotime($day) - strtotime($days[$i - 1])) / 86400) === 1) {
                $runs[count($runs) - 1]++;
            } else {
                $runs[] = 1;
            }
        }

        return $runs;
    }

    /** Semaine ISO « année-semaine ». L'année est celle de la semaine : le 1er janvier 2027 est en 2026-53. */
    public static function isoWeek(string $day): string
    {
        return date('o-W', strtotime($day));
    }

    /** Jours couverts par une absence, bornes incluses (au moins un). */
    public static function absenceDays(array $absence): int
    {
        return max(1, (int) round((strtotime($absence['end_date']) - strtotime($absence['start_date'])) / 86400) + 1);
    }

    /** Coefficient de Gini de la répartition des heures : 0 = parfaitement égale, proche de 1 = concentrée. */
    public static function gini(array $hours): float
    {
        $n = count($hours);
        if ($n <= 1 || array_sum($hours) <= 0) {
            return 0.0;
        }
        sort($hours);
        $weighted = 0;
        foreach ($hours as $i => $h) {
            $weighted += (2 * ($i + 1) - $n - 1) * $h;
        }

        return abs($weighted / ($n * array_sum($hours)));
    }

    /** Part des shifts modifiés après leur création, en pourcentage. */
    public static function modificationRate(array $shifts): int|float
    {
        $modified = count(array_filter($shifts, static fn(array $s): bool => !empty($s['updated_at'])));

        return $shifts !== [] ? round($modified / count($shifts) * 100, 1) : 0;
    }

    /** @return array{equityScore: float, efficiencyScore: int|float, stabilityScore: float} notes sur 100 */
    public static function scores(float $gini, int|float $netHours, int|float $grossHours, int|float $modificationRate): array
    {
        return [
            'equityScore'     => round((1 - $gini) * 100),
            'efficiencyScore' => $grossHours > 0 ? round($netHours / $grossHours * 100) : 100,
            'stabilityScore'  => round(max(0, 100 - $modificationRate)),
        ];
    }

    /**
     * Additionne une valeur par clé, dans l'ordre des shifts.
     *
     * @param \Closure(array, int): (int|string) $key
     * @param \Closure(array, int): (int|float) $value
     * @return array<int|string, int|float>
     */
    public static function sumBy(array $shifts, \Closure $key, \Closure $value): array
    {
        $sums = [];
        foreach ($shifts as $i => $s) {
            $k = $key($s, $i);
            $sums[$k] = ($sums[$k] ?? 0) + $value($s, $i);
        }

        return $sums;
    }
}
