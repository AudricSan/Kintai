<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Scheduling;

use kintai\Core\Exceptions\ForbiddenException;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\ShiftOverlaps;
use kintai\Core\Services\ShiftWriter;
use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\UI\ViewRenderer;

/** Page des conflits : shifts qui se chevauchent ou trop courts, et résolution (garder le plus récent). */
final class AdminShiftConflictController
{
    use HasAdminAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly UserRepositoryInterface $users,
        private readonly StoreRepositoryInterface $stores,
        private readonly ShiftRepositoryInterface $shifts,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly AuditLogger $auditLogger,
        private readonly ShiftWriter $writer,
    ) {}

    /**
     * GET /admin/shifts/conflicts — détecte les chevauchements de shifts par employé.
     */
    public function shiftConflicts(Request $request): Response
    {
        $managedIds = $this->managedIds($request);
        $usersMap   = $this->buildUsersMap();

        $filterStoreId = (int) ($request->query('store_id') ?? 0);
        $filterMonth   = $request->query('month') ?? '';
        if (!preg_match('/^\d{4}-\d{2}$/', $filterMonth)) { $filterMonth = ''; }

        $allShifts = $this->shiftsToCheck($managedIds, $filterMonth, $filterStoreId);
        $conflicts = ShiftOverlaps::pairs($allShifts);

        // Plus récent en premier
        usort($conflicts, fn($a, $b) => strcmp(
            $b['shift_a']['shift_date'] ?? '',
            $a['shift_a']['shift_date'] ?? ''
        ));

        $storesMap    = [];
        $storesMinMap = []; // store_id → min_shift_minutes (0 = non configuré)
        foreach ($this->availableStores($managedIds) as $s) {
            $sid                = (int) $s['id'];
            $storesMap[$sid]    = $s['name'] ?? '#' . $sid;
            $storesMinMap[$sid] = (int) ($s['min_shift_minutes'] ?? 0);
        }

        $typesMap = [];
        foreach ($this->shiftTypes->findAll() as $t) {
            $typesMap[(int) $t['id']] = $t;
        }

        // Shifts trop courts : durée < min_shift_minutes du store (si paramètre > 0)
        $tooShort = [];
        foreach ($allShifts as $s) {
            $sid = (int) ($s['store_id'] ?? 0);
            $min = $storesMinMap[$sid] ?? 0;
            if ($min <= 0) { continue; }
            $dur = (int) ($s['duration_minutes'] ?? 0);
            if ($dur > 0 && $dur < $min) {
                $tooShort[] = $s;
            }
        }
        usort($tooShort, fn($a, $b) => strcmp(
            ($b['shift_date'] ?? ''),
            ($a['shift_date'] ?? '')
        ));

        return Response::html($this->view->render('scheduling.shifts-conflicts', [
            'title'           => __('shift_conflicts_title'),
            'conflicts'       => $conflicts,
            'too_short'       => $tooShort,
            'stores_min_map'  => $storesMinMap,
            'users_map'       => $usersMap,
            'stores_map'      => $storesMap,
            'types_map'       => $typesMap,
            'filter_store_id' => $filterStoreId,
            'filter_month'    => $filterMonth,
        ], 'layout.app'));
    }

    /**
     * POST /admin/shifts/conflicts/resolve-newer
     * Conserve le shift le plus récent (ID le plus élevé) et supprime l'ancien.
     *   - Mode unitaire : id_keep + id_delete
     *   - Mode vrac     : bulk=1 + month (YYYY-MM) [+ store_id]
     */
    public function resolveNewerConflict(Request $request): Response
    {
        $managedIds = $this->managedIds($request);
        $bulk       = $request->post('bulk') === '1';
        $month      = trim($request->post('month', ''));
        $storeId    = (int) $request->post('store_id', 0);

        if (!$bulk) {
            // --- Mode unitaire ---
            $idKeep   = (int) $request->post('id_keep',   0);
            $idDelete = (int) $request->post('id_delete', 0);
            if ($idKeep <= 0 || $idDelete <= 0) {
                return Response::redirect($this->base() . '/admin/shifts/conflicts');
            }

            $shiftKeep   = $this->shifts->findById($idKeep);
            $shiftDelete = $this->shifts->findById($idDelete);
            if ($shiftKeep) {   $this->assertStoreAccess($request, (int) $shiftKeep['store_id']); }
            if ($shiftDelete) { $this->assertStoreAccess($request, (int) $shiftDelete['store_id']); }

            // L'un des deux a déjà disparu (double clic, page restée ouverte) : il n'y a plus de conflit à résoudre.
            if ($shiftKeep !== null && $shiftDelete !== null) {
                // Seule la suppression d'un shift réellement en conflit avec celui qu'on garde est permise : sinon la
                // route (shifts.update) servait à supprimer n'importe quel shift de ses magasins.
                if ($idKeep === $idDelete || !ShiftOverlaps::overlap($shiftKeep, $shiftDelete)) {
                    throw new ForbiddenException(__('error_shifts_not_in_conflict'));
                }
                $this->writer->delete($shiftDelete);
                $this->auditLogger->logUpdate($request, 'shift.conflict_resolved', 'shift', $idKeep, $shiftDelete, $shiftKeep, ['kept_id' => $idKeep, 'deleted_id' => $idDelete], (int) $shiftKeep['store_id']);
            }

            $qs = http_build_query(array_filter([
                'month'    => $month ?: null,
                'store_id' => $storeId ?: null,
                'success'  => 'conflict_resolved',
            ], fn($v) => $v !== null));
            return Response::redirect($this->base() . '/admin/shifts/conflicts?' . $qs);
        }

        // --- Mode vrac : résoudre tous les conflits du mois ---
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            return Response::redirect($this->base() . '/admin/shifts/conflicts');
        }

        $toDelete = [];
        foreach (ShiftOverlaps::pairs($this->shiftsToCheck($managedIds, $month, $storeId)) as $pair) {
            // Garder le plus récent (ID le plus élevé), supprimer l'ancien
            $toDelete[min((int) $pair['shift_a']['id'], (int) $pair['shift_b']['id'])] = true;
        }

        $deleted = 0;
        $deletedShifts = [];
        foreach (array_keys($toDelete) as $idDel) {
            $shift = $this->shifts->findById($idDel);
            if (!$shift) { continue; }
            $deletedShifts[] = $shift;
            $this->writer->delete($shift);
            $deleted++;
        }

        $this->auditLogger->logUpdate($request, 'shift.bulk_conflict_resolved', 'shift', null, $deletedShifts, [], [
            'month' => $month,
            'store_id' => $storeId,
        ], $storeId ?: null);

        $qs = http_build_query(array_filter([
            'month'    => $month,
            'store_id' => $storeId ?: null,
            'success'  => 'conflicts_resolved',
            'count'    => $deleted,
        ], fn($v) => $v !== null && $v !== 0));
        return Response::redirect($this->base() . '/admin/shifts/conflicts?' . $qs);
    }

    /**
     * Shifts où chercher des conflits. Avec un mois (YYYY-MM), seule sa plage est lue en base ; sans mois (''), tout
     * l'historique est nécessaire.
     *
     * @param int[]|null $managedIds
     * @return array<int, array>
     */
    private function shiftsToCheck(?array $managedIds, string $month, int $storeId): array
    {
        if ($month !== '') {
            $from   = $month . '-01';
            $to     = date('Y-m-t', strtotime($from));
            $shifts = array_values(array_filter(
                $this->shifts->findBetween($managedIds, $from, $to),
                fn($s) => ($s['shift_date'] ?? '') >= $from && ($s['shift_date'] ?? '') <= $to
            ));
        } else {
            $shifts = $this->filterByStore($this->shifts->findAll(), $managedIds);
        }

        return $storeId > 0
            ? array_values(array_filter($shifts, fn($s) => (int) ($s['store_id'] ?? 0) === $storeId))
            : $shifts;
    }
}
