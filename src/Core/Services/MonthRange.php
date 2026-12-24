<?php

declare(strict_types=1);

namespace kintai\Core\Services;

use DateTimeImmutable;

/** Suites de mois au format « YYYY-MM ». */
final class MonthRange
{
    /**
     * Les $count derniers mois, celui de $today compris, du plus ancien au plus récent.
     *
     * Le calcul part du 1er du mois : depuis un 31, « -1 month » vise un jour qui n'existe pas et retombe dans le mois
     * en cours (31 décembre - 1 mois = 1er décembre).
     *
     * @return list<string>
     */
    public static function last(string $today, int $count): array
    {
        $first  = new DateTimeImmutable(substr($today, 0, 7) . '-01');
        $months = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $months[] = $first->modify("-{$i} months")->format('Y-m');
        }

        return $months;
    }
}
