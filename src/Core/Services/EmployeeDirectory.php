<?php

declare(strict_types=1);

namespace kintai\Core\Services;

use kintai\Core\Auth\PermissionService;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;

/** Employés visibles par un gérant et leurs magasins : base commune de la liste du personnel et de ses exports. */
final class EmployeeDirectory
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * Employés des magasins gérés (tous si null). Les comptes supprimés (anonymisés) sont conservés pour l'historique,
     * mais plus listés. `is_admin` est calculé depuis les rôles (Owner = affectation globale sur le rôle système).
     *
     * @param int[]|null $managedIds
     * @return list<array>
     */
    public function visible(?array $managedIds): array
    {
        $memberIds = null;
        if ($managedIds !== null) {
            $memberIds = [];
            foreach ($managedIds as $storeId) {
                foreach ($this->storeUsers->findByStore($storeId) as $m) {
                    $memberIds[(int) $m['user_id']] = true;
                }
            }
        }

        $ownerIds = $this->permissions->ownerUserIds();
        $visible  = [];
        foreach ($this->users->findAll() as $user) {
            $userId = (int) $user['id'];
            if (!empty($user['deleted_at']) || ($memberIds !== null && !isset($memberIds[$userId]))) {
                continue;
            }
            $user['is_admin'] = in_array($userId, $ownerIds, true) ? 1 : 0;
            $visible[]        = $user;
        }

        return $visible;
    }

    /**
     * Magasins de chaque employé, limités à ceux donnés.
     *
     * @param int[] $storeIds
     * @return array<int, list<int>> id employé => ids magasins
     */
    public function storeIdsByUser(array $users, array $storeIds): array
    {
        $map = [];
        foreach ($users as $user) {
            $userId = (int) $user['id'];
            $ids    = array_map(static fn(array $m): int => (int) $m['store_id'], $this->storeUsers->findByUser($userId));
            $map[$userId] = array_values(array_filter($ids, static fn(int $id): bool => in_array($id, $storeIds, true)));
        }

        return $map;
    }

    /**
     * Filtre « magasin » de la page : 0 = tous, -1 = employés sans magasin, sinon l'identifiant du magasin.
     *
     * @param array<int, list<int>> $storeIdsByUser voir storeIdsByUser()
     */
    public static function filterByStore(array $users, array $storeIdsByUser, int $storeId): array
    {
        if ($storeId > 0) {
            return array_values(array_filter(
                $users,
                static fn(array $u): bool => in_array($storeId, $storeIdsByUser[(int) $u['id']] ?? [], true)
            ));
        }
        if ($storeId === -1) {
            return array_values(array_filter($users, static fn(array $u): bool => empty($storeIdsByUser[(int) $u['id']])));
        }

        return $users;
    }
}
