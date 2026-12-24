<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Staff;

use kintai\Core\Request;

/**
 * Garde d'accès des routes /admin/users/{id}/... Nécessite sur la classe utilisatrice : $this->permissions
 * (PermissionService) et $this->storeUsers (StoreUserRepositoryInterface).
 */
trait GuardsEmployeeAccess
{
    /**
     * Garde d'accès à l'employé ciblé par une route /admin/users/{id}/... : la permission doit être
     * accordée sur l'un de ses magasins (managed_store_ids ne dit que « quelque part »), et seul un
     * Owner peut agir sur un compte Owner — sans quoi un gérant pouvait réinitialiser le mot de passe
     * de l'Owner ou modifier un employé d'un autre magasin.
     */
    private function assertCanActOnUser(Request $request, int $userId, string $permissionKey): void
    {
        $authUser = $request->getAttribute('auth_user') ?? [];
        // Owner (is_admin est dérivé du rôle système par AuthService) : aucune restriction.
        if (!empty($authUser['is_admin'])) {
            return;
        }
        $storeIds = array_map(fn(array $m): int => (int) $m['store_id'], $this->storeUsers->findByUser($userId));
        $this->permissions->requireUserAccess($authUser, $permissionKey, $userId, $storeIds);
    }
}
