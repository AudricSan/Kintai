<?php

declare(strict_types=1);

namespace kintai\Core\Services\StoreStats;

use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Services\ShiftWageCalculator;

/** Fiche de paie d'un employé dans un magasin : lignes de shifts, répartition par type et retenues. */
final class PayslipCalculator
{
    /** Retenues proportionnelles au salaire : clé => [libellé, réglage du magasin qui donne le taux]. */
    private const RATE_DEDUCTIONS = [
        'health_insurance'     => ['ded_health_insurance', 'health_insurance_rate'],
        'pension'              => ['ded_pension', 'pension_rate'],
        'employment_insurance' => ['ded_employment_insurance', 'employment_insurance_rate'],
        'income_tax'           => ['ded_income_tax', 'income_tax_rate'],
    ];

    public function __construct(
        private readonly StoreStatsSource $source,
        private readonly StoreRepositoryInterface $stores,
        private readonly StoreUserRepositoryInterface $storeUsers,
    ) {}

    public function compute(int $storeId, int $userId, string $from, string $to): array
    {
        $shifts = array_filter(
            StoreStatsSource::within($this->source->shiftHistory($storeId), $from, $to),
            static fn(array $s): bool => (int) $s['user_id'] === $userId
        );
        usort($shifts, static fn(array $a, array $b): int => strcmp($a['shift_date'] . $a['start_time'], $b['shift_date'] . $b['start_time']));

        $types      = $this->source->typesOf($storeId);
        $rates      = $this->source->ratesOf($userId);
        $calculator = new ShiftWageCalculator();
        $wages      = array_map(static fn(array $s): array => $calculator->costOf($s, $types, $rates), $shifts);
        $rows       = array_map(
            static fn(array $s, array $wage): array => self::row($s, $wage, $types),
            $shifts,
            $wages
        );

        $totalCost = 0.0;
        foreach ($wages as $wage) {
            $totalCost += $wage['amount'];
        }

        $settings   = $this->stores->getDeductionSettings($storeId);
        $applies    = $this->subjectToDeductions($storeId, $userId) && !empty($settings['enabled']);
        $deductions = $applies ? self::deductions($settings, $totalCost) : [];
        // Impôt local additionné avant arrondi : le total peut différer d'un centime de la somme des lignes.
        $totalDeductions = $applies ? round(array_sum(array_column($deductions, 'exact')), 2) : 0.0;

        return [
            'since'             => $from,
            'today'             => $to,
            'shiftRows'         => $rows,
            'totalGrossMin'     => array_sum(array_column($wages, 'gross_minutes')),
            'totalNetMin'       => array_sum(array_column($wages, 'net_minutes')),
            'totalCost'         => round($totalCost, 2),
            'anyRate'           => in_array(true, array_column($rows, 'has_rate'), true),
            'type_breakdown'    => self::breakdown($wages),
            'deductions'        => array_map(static function (array $d): array {
                unset($d['exact']);

                return $d;
            }, $deductions),
            'totalDeductions'   => $totalDeductions,
            'netPay'            => $applies ? round($totalCost - $totalDeductions, 2) : $totalCost,
            'deductionsEnabled' => $applies,
        ];
    }

    private static function row(array $shift, array $wage, array $types): array
    {
        $typeId = $shift['shift_type_id'] ? (int) $shift['shift_type_id'] : null;

        return [
            'date'         => $shift['shift_date'],
            'type'         => $typeId ? ($types[$typeId]['name'] ?? '—') : '—',
            'start'        => substr($shift['start_time'] ?? '00:00', 0, 5),
            'end'          => substr($shift['end_time'] ?? '00:00', 0, 5),
            'gross_min'    => $wage['gross_minutes'],
            'pause_min'    => $wage['pause_minutes'],
            'net_min'      => $wage['net_minutes'],
            'rate'         => $wage['rate'],
            'cost'         => $wage['amount'],
            'has_rate'     => $wage['rate'] > 0,
            'has_override' => ($shift['hourly_rate_override'] ?? null) !== null || ($shift['net_minutes_override'] ?? null) !== null,
        ];
    }

    /** @return list<array{name: string, minutes: int|float, amount: float}> minutes et montant par type, par nom */
    private static function breakdown(array $wages): array
    {
        $byType = [];
        foreach ($wages as $wage) {
            foreach ($wage['breakdown'] as $part) {
                $key = $part['shift_type_id'] ?? 0;
                $byType[$key] ??= ['name' => $part['name'] ?: '—', 'minutes' => 0, 'amount' => 0.0];
                $byType[$key]['minutes'] += $part['minutes'];
                $byType[$key]['amount']  += $part['amount'];
            }
        }
        usort($byType, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $byType;
    }

    private function subjectToDeductions(int $storeId, int $userId): bool
    {
        $membershipId = (int) ($this->storeUsers->findMembership($storeId, $userId)['id'] ?? 0);

        return $membershipId > 0 && $this->storeUsers->getSubjectToDeductions($membershipId);
    }

    /** @return array<string, array> retenues non nulles ; « exact » est le montant à additionner au total */
    private static function deductions(array $settings, float $totalCost): array
    {
        $deductions = [];
        foreach (self::RATE_DEDUCTIONS as $key => [$label, $setting]) {
            $rate = (float) ($settings[$setting] ?? 0);
            if ($rate > 0) {
                $amount = round($totalCost * $rate / 100, 2);
                $deductions[$key] = ['label_key' => $label, 'amount' => $amount, 'rate' => $rate, 'is_flat' => false, 'exact' => $amount];
            }
        }
        $residentTax = (float) ($settings['resident_tax_monthly'] ?? 0);
        if ($residentTax > 0) {
            $deductions['resident_tax'] = ['label_key' => 'ded_resident_tax', 'amount' => round($residentTax, 2), 'rate' => $residentTax, 'is_flat' => true, 'exact' => $residentTax];
        }

        return $deductions;
    }
}
