<?php

declare(strict_types=1);

namespace kintai\Core\Services;

/**
 * Conflits d'horaire : deux shifts d'un même employé dont les plages se chevauchent. Un shift qui passe minuit se
 * termine le lendemain. Règle unique de la page des conflits et de leur résolution ; ni base de données, ni date du jour.
 */
final class ShiftOverlaps
{
    /** Vrai si les deux shifts sont du même employé et se chevauchent. */
    public static function overlap(array $a, array $b): bool
    {
        $userId = (int) ($a['user_id'] ?? 0);
        if ($userId <= 0 || $userId !== (int) ($b['user_id'] ?? 0)) {
            return false;
        }
        [$startA, $endA] = self::range($a);
        [$startB, $endB] = self::range($b);

        return $startA < $endB && $startB < $endA;
    }

    /**
     * Toutes les paires en conflit, employé par employé puis par ordre de début. Les shifts sans employé sont ignorés.
     *
     * @return list<array{user_id: int, shift_a: array, shift_b: array, overlap_minutes: int}>
     */
    public static function pairs(array $shifts): array
    {
        $byUser = [];
        foreach ($shifts as $shift) {
            $userId = (int) ($shift['user_id'] ?? 0);
            if ($userId > 0) {
                $byUser[$userId][] = $shift;
            }
        }

        $pairs = [];
        foreach ($byUser as $userId => $userShifts) {
            usort($userShifts, fn($a, $b) => strcmp(
                ($a['shift_date'] ?? '') . ($a['start_time'] ?? ''),
                ($b['shift_date'] ?? '') . ($b['start_time'] ?? '')
            ));
            $ranges = array_map(self::range(...), $userShifts);

            foreach ($userShifts as $i => $a) {
                [$startA, $endA] = $ranges[$i];
                for ($j = $i + 1, $n = count($userShifts); $j < $n; $j++) {
                    [$startB, $endB] = $ranges[$j];
                    if ($startB >= $endA) {
                        break; // triés par début : plus de chevauchement possible
                    }
                    if ($startA < $endB) {
                        $pairs[] = [
                            'user_id'         => $userId,
                            'shift_a'         => $a,
                            'shift_b'         => $userShifts[$j],
                            'overlap_minutes' => (int) ((min($endA, $endB) - max($startA, $startB)) / 60),
                        ];
                    }
                }
            }
        }

        return $pairs;
    }

    /** @return array{0: int|false, 1: int|false} début et fin (horodatages) */
    private static function range(array $shift): array
    {
        $date = (string) ($shift['shift_date'] ?? '');
        $end  = $shift['end_time'] ?? '00:00';

        return [
            strtotime($date . ' ' . ($shift['start_time'] ?? '00:00')),
            !empty($shift['cross_midnight'])
                ? strtotime(date('Y-m-d', strtotime($date . ' +1 day')) . ' ' . $end)
                : strtotime($date . ' ' . $end),
        ];
    }
}
