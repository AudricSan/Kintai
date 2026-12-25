<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Scheduling;

use kintai\Core\Exceptions\ForbiddenException;
use kintai\Core\Exceptions\NotFoundException;
use kintai\Core\Exceptions\ValidationException;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Extension\ShiftFormSections;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\ShiftWageCalculator;
use kintai\Core\Services\ShiftWriter;
use kintai\UI\ViewRenderer;
use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\Core\Services\ShiftServiceInterface;

/** Shifts : liste, création, modification, suppression. Vues du planning et conflits : contrôleurs voisins. */
final class AdminShiftController
{
    use HasAdminAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly UserRepositoryInterface $users,
        private readonly StoreRepositoryInterface $stores,
        private readonly ShiftRepositoryInterface $shifts,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly UserShiftTypeRateRepositoryInterface $userRates,
        private readonly AuditLogger $auditLogger,
        private readonly ShiftServiceInterface $shiftService,
        private readonly ShiftWriter $writer,
    ) {}

    /** @return array<int, array> id => type, pour les stores gérés (ou tous si Owner). */
    private function shiftTypesForManaged(?array $managedIds): array
    {
        return $managedIds === null
            ? $this->shiftTypes->findAll()
            : $this->shiftTypes->findByStores($managedIds);
    }

    /**
     * Champ d'ajustement manuel (taux horaire ou minutes actives) : vide = null
     * (calcul automatique), sinon la valeur saisie prime sur la résolution
     * habituelle de ShiftWageCalculator::costOf().
     */
    private function postedOverride(Request $request, string $field): int|float|null
    {
        $raw = trim($request->post($field, ''));
        if ($raw === '') {
            return null;
        }
        return $field === 'net_minutes_override' ? (int) $raw : (float) $raw;
    }

    /** Vrai si le manager a choisi de forcer l'horaire malgré l'avertissement. */
    private function warningForced(Request $request): bool
    {
        return $request->post('force_availability', '') === '1';
    }

    /**
     * Formulaire de shift. Avec un avertissement (valeurs saisies conservées), il propose Annuler ou Forcer l'horaire.
     *
     * @param array{code: string, message: string}|null $warning
     */
    private function shiftForm(Request $request, string $mode, array $shift, mixed $redirectTo, ?array $warning = null): Response
    {
        $managedIds = $this->managedIds($request);
        $memberIds  = $managedIds !== null ? $this->memberUserIds($managedIds) : null;
        $allUsers   = array_values(array_filter(
            $this->users->findAll(),
            fn($u) => $memberIds !== null ? in_array((int) $u['id'], $memberIds, true) : empty($u['deleted_at'])
        ));

        return Response::html($this->view->render('scheduling.shifts-form', [
            'title'       => $mode === 'edit' ? 'Modifier le shift #' . $shift['id'] : 'Nouveau shift',
            'mode'        => $mode,
            'shift'       => $shift,
            'all_users'   => $allUsers,
            'all_stores'  => $this->availableStores($managedIds),
            'all_types'   => $this->shiftTypesForManaged($managedIds),
            'redirect_to' => safe_redirect_path((string) $redirectTo, ''),
        ] + ($warning !== null ? ['shift_warning' => $warning['message']] : []), 'layout.app'));
    }

    /** Retour vers la page d'où vient la demande (redirect_to), sinon vers la liste des shifts. */
    private function redirectAfter(Request $request, string $success, ?string $successOnReturn = null): Response
    {
        $redirectTo = safe_redirect_path((string) $request->post('redirect_to', ''), '');
        if ($redirectTo !== '') {
            $sep = str_contains($redirectTo, '?') ? '&' : '?';
            return Response::redirect($redirectTo . $sep . 'success=' . ($successOnReturn ?? $success));
        }

        return Response::redirect($this->base() . '/admin/shifts?success=' . $success);
    }

    /** Champs du formulaire de shift tels que postés, pour le réafficher à l'identique. */
    private function postedShiftFields(Request $request): array
    {
        $fields = [];
        foreach (['store_id', 'user_id', 'shift_date', 'start_time', 'end_time', 'pause_minutes', 'notes', 'is_open', 'open_shift_note', 'hourly_rate_override', 'net_minutes_override'] as $name) {
            if ($request->hasPost($name)) {
                $fields[$name] = $request->post($name, '');
            }
        }
        return $fields;
    }

    public function shifts(Request $request): Response
    {
        $managedIds = $this->managedIds($request);
        $usersMap   = $this->shiftService->getUsersMap();
        $typesMap   = $this->shiftService->getShiftTypesMap();

        // Filtre mois (défaut = mois en cours)
        $filterMonth = $request->query('month') ?? date('Y-m');
        if (!preg_match('/^\d{4}-\d{2}$/', $filterMonth)) {
            $filterMonth = date('Y-m');
        }

        // Filtre store et personnel
        $filterStoreId = (int) ($request->query('store_id') ?? 0);
        $filterUserId  = (int) ($request->query('user_id')  ?? 0);

        // Get filtered shifts from service
        $allShifts = $this->shiftService->getShiftsForAdmin(
            $managedIds ?? array_map(fn($s) => (int) $s['id'], $this->stores->findAll()),
            $filterMonth,
            $filterStoreId,
            $filterUserId
        );

        // Tri (Keep it here for now as it depends on usersMap/typesMap)
        $sort = $request->query('sort') ?? 'date_asc';
        usort($allShifts, function ($a, $b) use ($sort, $usersMap, $typesMap) {
            $nameA  = $usersMap[(int) ($a['user_id'] ?? 0)] ?? '';
            $nameB  = $usersMap[(int) ($b['user_id'] ?? 0)] ?? '';
            $dateA  = ($a['shift_date'] ?? '') . ($a['start_time'] ?? '');
            $dateB  = ($b['shift_date'] ?? '') . ($b['start_time'] ?? '');
            $typeA  = strtolower($typesMap[(int) ($a['shift_type_id'] ?? 0)]['name'] ?? '');
            $typeB  = strtolower($typesMap[(int) ($b['shift_type_id'] ?? 0)]['name'] ?? '');
            $netA   = (int) ($a['duration_minutes'] ?? 0) - (int) ($a['pause_minutes'] ?? 0);
            $netB   = (int) ($b['duration_minutes'] ?? 0) - (int) ($b['pause_minutes'] ?? 0);
            return match ($sort) {
                'staff_asc'     => strcmp($nameA, $nameB) ?: strcmp($dateA, $dateB),
                'staff_desc'    => strcmp($nameB, $nameA) ?: strcmp($dateA, $dateB),
                'type_asc'      => strcmp($typeA, $typeB) ?: strcmp($dateA, $dateB),
                'type_desc'     => strcmp($typeB, $typeA) ?: strcmp($dateA, $dateB),
                'duration_asc'  => ($netA <=> $netB) ?: strcmp($dateA, $dateB),
                'duration_desc' => ($netB <=> $netA) ?: strcmp($dateA, $dateB),
                'date_asc'      => strcmp($dateA, $dateB),
                default         => strcmp($dateB, $dateA), // date_desc
            };
        });

        // Pour le filtre UI, ne proposer que les stores accessibles
        $storesMap = $this->buildStoresMap($managedIds);

        // Liste du personnel accessible pour le filtre
        $memberIds = $managedIds !== null ? $this->memberUserIds($managedIds) : null;
        $usersForFilter = [];
        foreach ($usersMap as $uid => $name) {
            if ($memberIds === null || in_array($uid, $memberIds, true)) {
                $usersForFilter[$uid] = $name;
            }
        }
        asort($usersForFilter);

        return Response::html($this->view->render('scheduling.shifts', [
            'title'            => 'Shifts',
            'shifts'           => $allShifts,
            'users_map'        => $usersMap,
            'stores_map'       => $storesMap,
            'types_map'        => $typesMap,
            'users_for_filter' => $usersForFilter,
            'filter_store_id'  => $filterStoreId,
            'filter_month'     => $filterMonth,
            'filter_user_id'   => $filterUserId,
            'sort'             => $sort,
            'can_manage'       => true,
        ], 'layout.app'));
    }

    public function createShift(Request $request): Response
    {
        $shift = ['is_open' => $request->query('is_open') === '1' ? 1 : 0];

        return $this->shiftForm($request, 'create', $shift, $request->query('redirect_to', ''));
    }

    /**
     * GET /admin/shifts/wage-preview — aperçu en direct de la décomposition par
     * tranche horaire pendant la saisie du formulaire (remplace l'ancien select
     * manuel de shift_type_id, supprimé car un shift peut chevaucher plusieurs
     * types). Mêmes règles de résolution des taux que ShiftWageCalculator::costOf().
     */
    public function wagePreview(Request $request): Response
    {
        $storeId = (int) $request->query('store_id', 0);
        $this->assertStoreAccess($request, $storeId);

        $startTime = (string) $request->query('start_time', '');
        $endTime   = (string) $request->query('end_time', '');
        if ($startTime === '' || $endTime === '') {
            return Response::json(['breakdown' => [], 'estimated_salary' => 0.0, 'dominant_type_id' => null]);
        }

        $start = strtotime($startTime);
        $end   = strtotime($endTime);
        $duration = (int) (($end - $start) / 60);
        if ($duration < 0) {
            $duration += 24 * 60;
        }
        $pauseMinutes = (int) $request->query('pause_minutes', 0);
        $netMinutes = max(0, $duration - $pauseMinutes);

        $userId = (int) $request->query('user_id', 0);
        $personalRates = [];
        if ($userId > 0) {
            foreach ($this->userRates->findByUser($userId) as $r) {
                $personalRates[(int) $r['shift_type_id']] = (float) $r['hourly_rate'];
            }
        }

        $wageCalc = new ShiftWageCalculator();
        $types    = $wageCalc->withPersonalRates(
            array_column($this->shiftTypes->findActive($storeId), null, 'id'),
            $personalRates
        );
        $result = $wageCalc->calculate($startTime, $endTime, $types, $netMinutes);

        return Response::json($result);
    }

    public function storeShift(Request $request): Response
    {
        $storeId = (int) $request->post('store_id', 0);
        $this->assertStoreAccess($request, $storeId);

        // Champs des sections de bundles (bourse aux shifts…, contrat 1.17) : pris en compte seulement s'ils sont déclarés.
        $sectionFields = ShiftFormSections::current()->fields();
        $data = ShiftWriter::normalize([
            'store_id'             => $storeId,
            'user_id'              => (int) $request->post('user_id', 0),
            'shift_date'           => $request->post('shift_date', ''),
            'start_time'           => $request->post('start_time', '08:00'),
            'end_time'             => $request->post('end_time', '16:00'),
            'pause_minutes'        => $request->post('pause_minutes', '') ?: 0,
            'notes'                => $request->post('notes', '') ?: null,
            'is_open'              => in_array('is_open', $sectionFields, true) && $request->post('is_open') === '1' ? 1 : 0,
            'open_shift_note'      => in_array('open_shift_note', $sectionFields, true) ? ($request->post('open_shift_note', '') ?: null) : null,
            'hourly_rate_override' => $this->postedOverride($request, 'hourly_rate_override'),
            'net_minutes_override' => $this->postedOverride($request, 'net_minutes_override'),
        ]);

        if ($this->writer->isOnLeave($data)) {
            return Response::redirect($this->base() . '/admin/shifts/create?error=timeoff_conflict&store_id=' . $storeId);
        }
        $warning = $this->warningForced($request) ? null : $this->writer->warning($data);
        if ($warning !== null) {
            return $this->shiftForm($request, 'create', $this->postedShiftFields($request), $request->post('redirect_to', ''), $warning);
        }

        $saved = $this->writer->create($data);

        $this->auditLogger->log($request, 'shift.created', 'shift', (int) ($saved['id'] ?? 0), [
            'store_id' => $storeId,
            'shift_date' => $data['shift_date'],
            'start' => $data['start_time'],
            'end' => $data['end_time'],
        ], $storeId);

        return $this->redirectAfter($request, 'created');
    }

    public function editShift(Request $request): Response
    {
        $shift = $this->shifts->findById((int) $request->param('id'));
        if ($shift === null) {
            throw new NotFoundException(__('error_shift_not_found'));
        }
        $this->assertStoreAccess($request, (int) $shift['store_id']);

        return $this->shiftForm($request, 'edit', $shift, $request->query('redirect_to', ''));
    }

    public function updateShift(Request $request): Response
    {
        $shift = $this->shifts->findById((int) $request->param('id'));
        if ($shift === null) {
            throw new NotFoundException(__('error_shift_not_found'));
        }
        $this->assertStoreAccess($request, (int) $shift['store_id']);

        $newStoreId = (int) $request->post('store_id', $shift['store_id']);
        // Vérifier aussi le store cible si changement
        if ($newStoreId !== (int) $shift['store_id']) {
            $this->assertStoreAccess($request, $newStoreId);
        }

        // Champs des sections de bundles (bourse aux shifts…, contrat 1.17), seulement s'ils sont déclarés ; champ absent :
        // état actuel conservé (audit du 13/10/2026, M12).
        $sectionFields = ShiftFormSections::current()->fields();
        $changes = [
            'store_id'      => $newStoreId,
            'user_id'       => (int) $request->post('user_id', $shift['user_id']),
            'shift_date'    => $request->post('shift_date', $shift['shift_date'] ?? ''),
            'start_time'    => $request->post('start_time', $shift['start_time']),
            'end_time'      => $request->post('end_time', $shift['end_time']),
            'pause_minutes' => $request->post('pause_minutes', $shift['pause_minutes'] ?? 0) ?: 0,
            'is_open'       => in_array('is_open', $sectionFields, true)
                ? $request->postFlag('is_open', $shift['is_open'] ?? 0)
                : (int) ($shift['is_open'] ?? 0),
        ];
        if ($request->hasPost('notes')) {
            $changes['notes'] = $request->post('notes', '') ?: null;
        }
        if (in_array('open_shift_note', $sectionFields, true) && $request->hasPost('open_shift_note')) {
            $changes['open_shift_note'] = $request->post('open_shift_note', '') ?: null;
        }
        foreach (['hourly_rate_override', 'net_minutes_override'] as $field) {
            if ($request->hasPost($field)) {
                $changes[$field] = $this->postedOverride($request, $field);
            }
        }
        $changes = ShiftWriter::normalize($changes);
        $target  = array_merge($shift, $changes);

        if ($this->writer->isOnLeave($target)) {
            return Response::redirect($this->base() . '/admin/shifts/' . $shift['id'] . '/edit?error=timeoff_conflict');
        }
        $warning = $this->warningForced($request) ? null : $this->writer->warning($target, $shift);
        if ($warning !== null) {
            return $this->shiftForm($request, 'edit', array_merge($shift, $this->postedShiftFields($request)), $request->post('redirect_to', ''), $warning);
        }

        $saved = $this->writer->update($shift, $changes, $this->actorId($request));

        $this->auditLogger->logUpdate($request, 'shift.updated', 'shift', (int) $shift['id'], $shift, $saved, [], $newStoreId);

        return $this->redirectAfter($request, 'updated');
    }

    private function actorId(Request $request): ?int
    {
        return (int) ($request->getAttribute('auth_user')['id'] ?? 0) ?: null;
    }

    public function deleteShift(Request $request): Response
    {
        $id    = (int) $request->param('id');
        $shift = $this->shifts->findById($id);
        if ($shift !== null) {
            $this->assertStoreAccess($request, (int) $shift['store_id']);
            $this->writer->delete($shift);
        }
        $this->auditLogger->log($request, 'shift.deleted', 'shift', $id, [
            'shift_date' => $shift['shift_date'] ?? null,
        ], $shift ? (int) $shift['store_id'] : null);

        return $this->redirectAfter($request, 'deleted', 'conflict_resolved');
    }

    /**
     * POST /admin/shifts/bulk-delete — supprime plusieurs shifts en une opération.
     * Body : ids[] = tableau d'IDs, redirect_month, redirect_store
     */
    public function bulkDeleteShifts(Request $request): Response
    {
        $managedIds = $this->managedIds($request);
        $ids        = $request->post('ids') ?? [];
        if (!is_array($ids) || empty($ids)) {
            return Response::redirect($this->base() . '/admin/shifts');
        }
        // Limite côté serveur : 100 IDs maximum
        $ids = array_slice($ids, 0, 100);

        $deleted    = 0;
        $deletedIds = [];
        foreach ($ids as $rawId) {
            $id    = (int) $rawId;
            if ($id <= 0) { continue; }
            $shift = $this->shifts->findById($id);
            if (!$shift) { continue; }
            // Vérification d'accès au store
            $storeId = (int) ($shift['store_id'] ?? 0);
            if ($managedIds !== null && !in_array($storeId, $managedIds, true)) { continue; }
            $this->writer->delete($shift);
            $deletedIds[] = $id;
            $deleted++;
        }

        if ($deleted > 0) {
            $this->auditLogger->log($request, 'shift.bulk_deleted', 'shift', null, [
                'ids' => $deletedIds,
                'count' => $deleted,
            ]);
        }

        $month = $request->post('redirect_month') ?? date('Y-m');
        $store = (int) ($request->post('redirect_store') ?? 0);
        $qs    = http_build_query(array_filter([
            'month'    => $month,
            'store_id' => $store ?: null,
            'success'  => 'bulk_deleted',
            'count'    => $deleted,
        ], fn($v) => $v !== null && $v !== 0 && $v !== ''));
        return Response::redirect($this->base() . '/admin/shifts?' . $qs);
    }

    /**
     * POST /admin/shifts/quick — Création rapide JSON (drag & drop timeline).
     */
    public function quickShift(Request $request): Response
    {
        $body    = $request->json() ?? [];
        $storeId = (int) ($body['store_id'] ?? 0);

        try {
            $this->assertStoreAccess($request, $storeId);
        } catch (ForbiddenException) {
            return Response::json(['error' => __('error_access_denied')], 403);
        }

        $sectionFields = ShiftFormSections::current()->fields();
        try {
            $data = ShiftWriter::normalize([
                'store_id'        => $storeId,
                'user_id'         => (int) ($body['user_id'] ?? 0),
                'shift_date'      => $body['shift_date'] ?? '',
                'start_time'      => $body['start_time'] ?? '08:00',
                'end_time'        => $body['end_time'] ?? '16:00',
                'pause_minutes'   => $body['pause_minutes'] ?? 0,
                'notes'           => trim($body['notes'] ?? '') ?: null,
                'open_shift_note' => in_array('open_shift_note', $sectionFields, true) ? (trim($body['open_shift_note'] ?? '') ?: null) : null,
                'is_open'         => in_array('is_open', $sectionFields, true) && !empty($body['is_open']) ? 1 : 0,
            ]);
        } catch (ValidationException $e) {
            return Response::json(['error' => $e->getMessage()], 422);
        }

        $refusal = $this->writer->refusal($data, null, !empty($body['force_availability']));
        if ($refusal !== null) {
            return Response::json($refusal, 409);
        }

        $saved = $this->writer->create($data);

        $this->auditLogger->log($request, 'shift.created', 'shift', (int) ($saved['id'] ?? 0), [
            'store_id' => $storeId,
            'shift_date' => $data['shift_date'],
            'start' => $data['start_time'],
            'end' => $data['end_time'],
            'via' => 'drag',
        ], $storeId);

        return Response::json($saved, 201);
    }

    /**
     * POST /admin/shifts/{id}/move — déplace un shift (heure) via drag & drop.
     * Corps JSON : { shift_date?, start_time, end_time }
     * Retourne le shift mis à jour en JSON.
     */
    public function moveShift(Request $request): Response
    {
        $shift = $this->shifts->findById((int) $request->param('id'));
        if ($shift === null) {
            return Response::json(['error' => __('error_shift_not_found')], 404);
        }
        try {
            $this->assertStoreAccess($request, (int) $shift['store_id']);
        } catch (ForbiddenException) {
            return Response::json(['error' => __('error_access_denied')], 403);
        }

        $body = $request->json() ?? [];
        try {
            $changes = ShiftWriter::normalize([
                'shift_date' => $body['shift_date'] ?? $shift['shift_date'],
                'start_time' => $body['start_time'] ?? $shift['start_time'],
                'end_time'   => $body['end_time'] ?? $shift['end_time'],
            ]);
        } catch (ValidationException $e) {
            return Response::json(['error' => $e->getMessage()], 422);
        }

        $refusal = $this->writer->refusal(array_merge($shift, $changes), $shift, !empty($body['force_availability']));
        if ($refusal !== null) {
            return Response::json($refusal, 409);
        }

        $saved = $this->writer->update($shift, $changes, $this->actorId($request));

        $this->auditLogger->logUpdate($request, 'shift.moved', 'shift', (int) $shift['id'], $shift, $saved, [], (int) $shift['store_id']);

        return Response::json($saved);
    }
}
