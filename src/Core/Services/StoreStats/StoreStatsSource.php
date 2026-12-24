<?php

declare(strict_types=1);

namespace kintai\Core\Services\StoreStats;

use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;

/** Lectures communes à toutes les statistiques de magasin. Aucun calcul ici. */
final class StoreStatsSource
{
    public function __construct(
        private readonly ShiftRepositoryInterface $shifts,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly UserShiftTypeRateRepositoryInterface $userRates,
        private readonly UserRepositoryInterface $users,
    ) {}

    /** Shifts non supprimés de la période (bornes incluses), lus pour cette seule période. */
    public function shiftsBetween(int $storeId, string $from, string $to): array
    {
        return array_values(array_filter(
            $this->shifts->findByStoreBetween($storeId, $from, $to),
            static fn(array $s): bool => empty($s['deleted_at'])
        ));
    }

    /**
     * Tout l'historique non supprimé du magasin, dans l'ordre de findByStore(). Cet ordre n'est pas forcément celui de
     * shiftsBetween() : ne pas remplacer l'un par l'autre sans vérifier les listes affichées (« derniers shifts »).
     */
    public function shiftHistory(int $storeId): array
    {
        return array_values(array_filter(
            $this->shifts->findByStore($storeId),
            static fn(array $s): bool => empty($s['deleted_at'])
        ));
    }

    /** Shifts d'une liste dont la date est dans la période (bornes incluses). */
    public static function within(array $shifts, string $from, string $to): array
    {
        return array_values(array_filter(
            $shifts,
            static fn(array $s): bool => $s['shift_date'] >= $from && $s['shift_date'] <= $to
        ));
    }

    public function members(int $storeId): array
    {
        return $this->storeUsers->findByStore($storeId);
    }

    /** @return list<int> */
    public function memberIds(int $storeId): array
    {
        return self::idsOf($this->members($storeId));
    }

    /** @return list<int> */
    public static function idsOf(array $members): array
    {
        return array_values(array_map(static fn(array $m): int => (int) $m['user_id'], $members));
    }

    /** @return array<int, array> types visibles dans le magasin, par identifiant */
    public function typesOf(int $storeId): array
    {
        return array_column($this->shiftTypes->findByStore($storeId), null, 'id');
    }

    /** @return array<int, float> shift_type_id => taux horaire personnel */
    public function ratesOf(int $userId): array
    {
        $rates = [];
        foreach ($this->userRates->findByUser($userId) as $r) {
            $rates[(int) $r['shift_type_id']] = (float) $r['hourly_rate'];
        }

        return $rates;
    }

    /**
     * @param list<int> $userIds
     * @return array<int, array<int, float>> user_id => taux personnels ; un employé sans taux est absent
     */
    public function ratesByUser(array $userIds): array
    {
        $rates = [];
        foreach ($userIds as $userId) {
            $own = $this->ratesOf($userId);
            if ($own !== []) {
                $rates[$userId] = $own;
            }
        }

        return $rates;
    }

    /**
     * Tous les utilisateurs, par identifiant. Cette liste va jusqu'aux vues et exports : le hachage du mot de passe
     * n'a rien à y faire, même s'il n'est jamais affiché.
     *
     * @return array<int, array>
     */
    public function usersById(): array
    {
        $users = [];
        foreach ($this->users->findAll() as $u) {
            unset($u['password_hash']);
            $users[(int) $u['id']] = $u;
        }

        return $users;
    }
}
