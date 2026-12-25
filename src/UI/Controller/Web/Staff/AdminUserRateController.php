<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Staff;

use kintai\Core\Auth\PermissionService;
use kintai\Core\Exceptions\NotFoundException;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AuditLogger;
use kintai\UI\Controller\Web\HasAdminAccess;

/** Taux horaires d'un employé, par type de shift. */
final class AdminUserRateController
{
    use HasAdminAccess;
    use GuardsEmployeeAccess;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly UserShiftTypeRateRepositoryInterface $userRates,
        private readonly AuditLogger $auditLogger,
        private readonly PermissionService $permissions,
    ) {}

    public function setUserRate(Request $request): Response
    {
        $userId = (int) $request->param('id');
        $user   = $this->users->findById($userId);
        if ($user === null) {
            throw new NotFoundException(__('error_user_not_found'));
        }
        $this->assertCanActOnUser($request, $userId, 'employees.update');

        $shiftTypeId = (int) $request->post('shift_type_id', 0);
        $rateRaw     = $request->post('hourly_rate', '');

        // Vérifier que le type de shift est activé sur au moins un store accessible
        $type = $this->shiftTypes->findById($shiftTypeId);
        if ($type !== null) {
            $this->assertAnyStoreAccess($request, $this->shiftTypes->getStoreIds($shiftTypeId));
        }

        $existing = $this->userRates->findRate($userId, $shiftTypeId);

        if ($rateRaw === '') {
            if ($existing !== null) {
                $this->userRates->delete((int) $existing['id']);
                $this->auditLogger->log($request, 'user_rate.deleted', 'user_rate', (int) $existing['id'], [
                    'user_id'       => $userId,
                    'shift_type_id' => $shiftTypeId,
                ]);
            }
        } else {
            $data = [
                'user_id'       => $userId,
                'shift_type_id' => $shiftTypeId,
                'hourly_rate'   => (float) $rateRaw,
            ];
            if ($existing !== null) {
                $data = array_merge($existing, $data);
            }
            $saved = $this->userRates->save($data);
            if ($existing !== null) {
                $this->auditLogger->logUpdate($request, 'user_rate.saved', 'user_rate', (int) ($saved['id'] ?? 0), $existing, $saved, [
                    'user_id'       => $userId,
                    'shift_type_id' => $shiftTypeId,
                ], null, null);
            } else {
                $this->auditLogger->log($request, 'user_rate.saved', 'user_rate', (int) ($saved['id'] ?? 0), [
                    'user_id'       => $userId,
                    'shift_type_id' => $shiftTypeId,
                    'hourly_rate'   => (float) $rateRaw,
                ]);
            }
        }

        return Response::redirect($this->base() . '/admin/users/' . employee_segment($userId) . '/edit?success=rate_updated');
    }

    public function deleteUserRate(Request $request): Response
    {
        $userId = (int) $request->param('id');
        $rid    = (int) $request->param('rid');
        $this->assertCanActOnUser($request, $userId, 'employees.update');

        $rate = $this->userRates->findById($rid);
        if ($rate !== null && (int) $rate['user_id'] === $userId) {
            $type = $this->shiftTypes->findById((int) $rate['shift_type_id']);
            if ($type !== null) {
                $this->assertAnyStoreAccess($request, $this->shiftTypes->getStoreIds((int) $type['id']));
            }
            $this->userRates->delete($rid);
            $this->auditLogger->log($request, 'user_rate.deleted', 'user_rate', $rid, [
                'user_id'       => $userId,
                'shift_type_id' => $rate['shift_type_id'] ?? null,
            ]);
        }

        return Response::redirect($this->base() . '/admin/users/' . employee_segment($userId) . '/edit?success=rate_deleted');
    }
}
