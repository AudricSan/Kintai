<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Staff;

use kintai\Core\Auth\CredentialRevoker;
use kintai\Core\Auth\UserAnonymizer;
use kintai\Core\Auth\OwnerGuard;
use kintai\Core\Auth\PermissionService;
use kintai\Core\Exceptions\NotFoundException;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\UserDisplayName;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\EmployeeDirectory;
use kintai\Core\Services\EmployeeStatsService;
use kintai\Core\Services\RoleAssignmentSyncService;
use kintai\Core\Validation\ColorRule;
use kintai\UI\ViewRenderer;
use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\Core\Routing\EmployeeRouteBinder;

/** Employés : liste, fiche, modification, suppression. Création, exports et taux horaires : contrôleurs voisins. */
final class AdminUserController
{
    use HasAdminAccess;
    use GuardsEmployeeAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly UserRepositoryInterface $users,
        private readonly StoreRepositoryInterface $stores,
        private readonly ShiftRepositoryInterface $shifts,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly UserShiftTypeRateRepositoryInterface $userRates,
        private readonly AuditLogger $auditLogger,
        private readonly RoleAssignmentSyncService $roleSync,
        private readonly PermissionService $permissions,
        private readonly OwnerGuard $ownerGuard,
        private readonly EmployeeDirectory $directory,
        // Optionnel pour les tests qui construisent le contrôleur à la main.
        private readonly ?CredentialRevoker $revoker = null,
        private readonly ?UserAnonymizer $anonymizer = null,
    ) {}

    /** Le conteneur l'injecte toujours ; un test qui supprime un compte doit le fournir. */
    private function anonymizer(): UserAnonymizer
    {
        return $this->anonymizer ?? throw new \LogicException('UserAnonymizer requis pour supprimer un compte.');
    }

    public function users(Request $request): Response
    {
        $managedIds = $this->managedIds($request);

        $users = $this->directory->visible($managedIds);

        // Statistiques du mois en cours — même source que le dashboard employé et le
        // rapport de salaire (ShiftWageCalculator::costOf() via EmployeeStatsService),
        // pour que ce montant "Salaire est." ne diverge plus des autres pages.
        $employeeStatsService = new EmployeeStatsService(
            $this->shifts,
            $this->shiftTypes,
            $this->userRates,
            $this->storeUsers,
            $this->stores,
        );

        $userStats = [];
        $userIds   = array_map(static fn(array $u): int => (int) $u['id'], $users);
        foreach ($employeeStatsService->calculateMany($userIds) as $uid => $stats) {
            $userStats[$uid] = [
                'hours_month'   => $stats['hours_month'],
                'hours_week'    => $stats['hours_week'],
                'estimated_pay' => $stats['estimated_pay'],
            ];
        }

        $availableStores = $this->availableStores($managedIds);
        $storeCurrency   = strtoupper(trim($availableStores[0]['currency'] ?? 'JPY'));
        $storeCurrencyStyle = store_currency_style($availableStores[0] ?? null);

        // Map store id → name
        $storeNames = [];
        $availableStoreIds = [];
        foreach ($availableStores as $s) {
            $sid = (int) $s['id'];
            $storeNames[$sid] = $s['name'];
            $availableStoreIds[] = $sid;
        }

        // Magasins de chaque employé, et le premier (liens stats/paie)
        $userStoreIds = $this->directory->storeIdsByUser($users, $availableStoreIds);
        $userStoreMap = array_map(static fn(array $ids): int => $ids[0], array_filter($userStoreIds));

        // Filtre par magasin
        $filterStoreId = (int) ($request->query('store_id') ?? 0);
        $users         = EmployeeDirectory::filterByStore($users, $userStoreIds, $filterStoreId);

        // Recherche texte (nom, code employé, email) — appliquée entièrement
        // côté client (voir kana-search.js/users-list-search.js) pour un
        // filtrage instantané, tolérant à la langue (romaji/hiragana/kana
        // vers un nom stocké en kanji, via les furigana_*) et sans
        // rechargement de page à chaque frappe. `$search` ne sert ici qu'à
        // pré-remplir le champ pour un lien direct (`?search=...`).
        $search = trim((string) ($request->query('search') ?? ''));

        // Tri
        $sort = $request->query('sort') ?? 'name_asc';
        usort($users, function ($a, $b) use ($sort, $userStats) {
            $nameA   = strtolower($a['display_name'] ?? $a['email'] ?? '');
            $nameB   = strtolower($b['display_name'] ?? $b['email'] ?? '');
            $emailA  = strtolower($a['email'] ?? '');
            $emailB  = strtolower($b['email'] ?? '');
            $roleA   = (int) ($a['is_admin'] ?? 0);
            $roleB   = (int) ($b['is_admin'] ?? 0);
            $statA   = (int) (!empty($a['is_active']) && empty($a['deleted_at']));
            $statB   = (int) (!empty($b['is_active']) && empty($b['deleted_at']));
            $hA      = $userStats[(int) ($a['id'] ?? 0)]['hours_month'] ?? 0;
            $hB      = $userStats[(int) ($b['id'] ?? 0)]['hours_month'] ?? 0;
            return match ($sort) {
                'name_desc'   => strcmp($nameB, $nameA),
                'email_asc'   => strcmp($emailA, $emailB) ?: strcmp($nameA, $nameB),
                'email_desc'  => strcmp($emailB, $emailA) ?: strcmp($nameA, $nameB),
                'role_asc'    => $roleA <=> $roleB ?: strcmp($nameA, $nameB),
                'role_desc'   => $roleB <=> $roleA ?: strcmp($nameA, $nameB),
                'status_asc'  => $statA <=> $statB ?: strcmp($nameA, $nameB),
                'status_desc' => $statB <=> $statA ?: strcmp($nameA, $nameB),
                'hours_asc'   => $hA <=> $hB ?: strcmp($nameA, $nameB),
                'hours_desc'  => $hB <=> $hA ?: strcmp($nameA, $nameB),
                default       => strcmp($nameA, $nameB), // name_asc
            };
        });

        return Response::html($this->view->render('staff.users', [
            'title'            => 'Personnel',
            'users'            => $users,
            'user_stats'       => $userStats,
            'month_label'      => month_label(date('Y-m')),
            'store_currency'   => $storeCurrency,
            'store_currency_symbol_style' => $storeCurrencyStyle,
            'sort'             => $sort,
            'available_stores' => $availableStores,
            'store_names'      => $storeNames,
            'user_store_ids'   => $userStoreIds,
            'user_store_map'   => $userStoreMap,
            'filter_store_id'  => $filterStoreId,
            'filter_search'    => $search,
        ], 'layout.app'));
    }

    /**
     * Vérifie en temps réel si un code employé est disponible. Retourne JSON {available: bool}.
     * `exclude_id` (édition) : ignore la correspondance si c'est le propre code de l'utilisateur en cours d'édition.
     */
    public function checkEmployeeCode(Request $request): Response
    {
        $code = strtoupper(trim($request->query('code', '')));
        if ($code === '') {
            return Response::json(['available' => true]);
        }
        $existing  = $this->users->findByEmployeeCode($code);
        $excludeId = (int) $request->query('exclude_id', 0);
        $taken     = $existing !== null && (int) $existing['id'] !== $excludeId;
        return Response::json(['available' => !$taken]);
    }

    /**
     * Vérifie en temps réel si une adresse email est disponible. Retourne JSON {available: bool}.
     * `exclude_id` (édition) : ignore la correspondance si c'est le propre email de l'utilisateur en cours d'édition.
     */
    public function checkEmail(Request $request): Response
    {
        $email = trim($request->query('email', ''));
        if ($email === '') {
            return Response::json(['available' => true]);
        }
        $existing  = $this->users->findByEmail($email);
        $excludeId = (int) $request->query('exclude_id', 0);
        $taken     = $existing !== null && (int) $existing['id'] !== $excludeId;
        return Response::json(['available' => !$taken]);
    }

    public function editUser(Request $request): Response
    {
        $user = $this->users->findById((int) $request->param('id'));
        if ($user === null) {
            throw new NotFoundException(__('error_user_not_found'));
        }
        $this->assertCanActOnUser($request, (int) $user['id'], 'employees.view');

        $userId = (int) $user['id'];
        $user['is_admin'] = in_array($userId, $this->permissions->ownerUserIds(), true) ? 1 : 0;

        // Shift types des stores où l'utilisateur est membre
        $memberships   = $this->storeUsers->findByUser($userId);
        $userStoreIds  = array_map(fn($m) => (int) $m['store_id'], $memberships);
        $userStoreIds  = array_unique($userStoreIds);

        $userShiftTypes = empty($userStoreIds)
            ? []
            : $this->shiftTypes->findByStores($userStoreIds);

        // Taux actuels indexés par shift_type_id
        $userRates = [];
        foreach ($this->userRates->findByUser($userId) as $r) {
            $userRates[(int) $r['shift_type_id']] = $r;
        }

        // Map store_id → store name pour l'affichage
        $storesMap = [];
        foreach ($this->stores->findAllWithDeleted() as $s) {
            $storesMap[(int) $s['id']] = $s['name'] ?? '#' . $s['id'];
        }

        // Un type peut désormais couvrir plusieurs stores : n'afficher, pour
        // chaque type, que ses stores en commun avec ceux de cet employé
        // (les autres stores éventuels du type n'ont pas de sens dans ce tableau).
        $typeStoreNames = [];
        foreach ($userShiftTypes as $t) {
            $tid = (int) $t['id'];
            $names = array_values(array_filter(array_map(
                fn($sid) => $storesMap[$sid] ?? null,
                array_intersect($this->shiftTypes->getStoreIds($tid), $userStoreIds),
            )));
            sort($names);
            $typeStoreNames[$tid] = $names;
        }

        // Types de shift groupés par store (tableau Stores fusionné : une ligne par
        // couple store/type, Store/Rôle/Cotisations en rowspan sur ce groupe).
        $shiftTypesByStore = [];
        foreach ($userShiftTypes as $t) {
            $tid = (int) $t['id'];
            foreach (array_intersect($this->shiftTypes->getStoreIds($tid), $userStoreIds) as $sid) {
                $shiftTypesByStore[$sid][] = $t;
            }
        }

        // Appartenance aux stores (enrichie avec nom du store, rôle, cotisations)
        $roleMap = $this->roleSync->storeRoleMapForUser($userId);
        $userMemberships = [];
        foreach ($memberships as $m) {
            $sid = (int) $m['store_id'];
            $mid = (int) ($m['id'] ?? 0);
            $userMemberships[] = array_merge($m, [
                'store_name'         => $storesMap[$sid] ?? '#' . $sid,
                'role_name'          => $roleMap[$sid]['name'] ?? '—',
                'role_id'            => $roleMap[$sid]['role_id'] ?? null,
                'role_is_managing'   => !empty($roleMap[$sid]['is_managing']),
                'store_ded_settings' => $this->stores->getDeductionSettings($sid),
                'ded_overrides'      => ['subject_to_deductions' => $mid > 0 ? $this->storeUsers->getSubjectToDeductions($mid) : false],
            ]);
        }

        // Stores disponibles pour ajouter l'utilisateur (ceux où il n'est pas encore)
        $availableStores = array_values(array_filter(
            $this->availableStores($this->managedIds($request)),
            fn($s) => !in_array((int) $s['id'], $userStoreIds, true)
        ));

        $this->auditLogger->log($request, 'user.viewed', 'user', $userId, [], $userStoreIds[0] ?? null);

        return Response::html($this->view->render('staff.users-form', [
            'title'            => 'Modifier ' . htmlspecialchars($user['display_name'] ?? ''),
            'mode'             => 'edit',
            'user'             => $user,
            'user_shift_types' => $userShiftTypes,
            'shift_types_by_store' => $shiftTypesByStore,
            'user_rates'       => $userRates,
            'stores_map'       => $storesMap,
            'type_store_names' => $typeStoreNames,
            'user_memberships' => $userMemberships,
            'available_stores' => $availableStores,
            'all_stores'       => $this->availableStores($this->managedIds($request)),
            'assignable_roles'      => $this->roleSync->assignableStoreRoles(),
            'default_store_role_id' => (int) ($this->roleSync->defaultStoreRole()['id'] ?? 0),
            'owner_role_name'       => (string) ($this->roleSync->ownerRole()['name'] ?? __('admin')),
        ], 'layout.app'));
    }

    public function updateUser(Request $request): Response
    {
        $user = $this->users->findById((int) $request->param('id'));
        if ($user === null) {
            throw new NotFoundException(__('error_user_not_found'));
        }
        $this->assertCanActOnUser($request, (int) $user['id'], 'employees.update');
        ColorRule::assert($request->post('color', $user['color'] ?? '#3B82F6'));

        // Un Owner ne se désactive pas lui-même, et le dernier Owner actif ne peut être ni désactivé ni dégradé.
        // Champ absent de la requête : état actuel conservé (audit du 13/10/2026, M12). Avant, une requête sans
        // is_active désactivait le compte, et sans is_admin (envoyée par un Owner) lui retirait le statut Owner.
        $newIsActive  = $request->postFlag('is_active', $user['is_active'] ?? 1);
        $newIsOwner   = $request->postFlag('is_admin', $this->ownerGuard->isOwner((int) $user['id'])) === 1;
        $deactivating = !empty($user['is_active']) && $newIsActive === 0;
        $demoting     = !empty($request->getAttribute('auth_user')['is_admin']) && !$newIsOwner;
        if ($deactivating) {
            $this->ownerGuard->assertNotSelfUnlessOwner((int) ($request->getAttribute('auth_user')['id'] ?? 0), (int) $user['id']);
        }
        if ($deactivating || $demoting) {
            $this->ownerGuard->assertCanRemoveOwner((int) ($request->getAttribute('auth_user')['id'] ?? 0), (int) $user['id']);
        }

        $email = trim($request->post('email', $user['email'] ?? ''));
        if ($email !== ($user['email'] ?? '')) {
            $existing = $this->users->findByEmail($email);
            if ($existing !== null && (int) $existing['id'] !== (int) $user['id']) {
                return $this->updateUserError($request, $user, 'email_taken');
            }
        }

        $lastName  = trim($request->post('last_name', $user['last_name'] ?? ''));
        $firstName = trim($request->post('first_name', $user['first_name'] ?? ''));
        if ($lastName === '' || $firstName === '') {
            return $this->updateUserError($request, $user, 'name_required');
        }

        $furiganaLastName  = trim($request->post('furigana_last_name', $user['furigana_last_name'] ?? ''));
        $furiganaFirstName = trim($request->post('furigana_first_name', $user['furigana_first_name'] ?? ''));
        if ($furiganaLastName === '' || $furiganaFirstName === '') {
            return $this->updateUserError($request, $user, 'furigana_required');
        }

        $empCode = strtoupper(trim((string) $request->post('employee_code', $user['employee_code'] ?? ''))) ?: null;
        if ($empCode !== null && !EmployeeRouteBinder::isValidCode($empCode)) {
            return $this->updateUserError($request, $user, 'employee_code_invalid_url');
        }
        $holder = $empCode !== null ? $this->users->findByEmployeeCode($empCode) : null;
        if ($holder !== null && (int) $holder['id'] !== (int) $user['id']) {
            return $this->updateUserError($request, $user, 'employee_code_taken');
        }
        // Champ facultatif : vide = null, absent = valeur actuelle.
        $optional = fn(string $field): mixed => $request->hasPost($field) ? ($request->post($field, '') ?: null) : ($user[$field] ?? null);
        $data = array_merge($user, [
            // Absent : valeur actuelle ; vide : « Nom Prénom » (UserDisplayName).
            'display_name'       => UserDisplayName::resolve($request->post('display_name', $user['display_name'] ?? ''), $firstName, $lastName),
            'first_name'         => $firstName,
            'last_name'          => $lastName,
            'email'              => $email,
            'phone'              => $optional('phone'),
            'mobile_phone'       => $optional('mobile_phone'),
            'furigana_last_name'  => $furiganaLastName,
            'furigana_first_name' => $furiganaFirstName,
            'gender'             => $optional('gender'),
            'tax_classification' => $optional('tax_classification'),
            'birth_date'         => $optional('birth_date'),
            'education'          => $optional('education'),
            'postal_code'        => $optional('postal_code'),
            'address'            => $optional('address'),
            'guarantor_name'     => $optional('guarantor_name'),
            'guarantor_phone'    => $optional('guarantor_phone'),
            'color'              => $request->post('color', $user['color'] ?? '#3B82F6'),
            'employee_code'      => $empCode,
            'is_active'          => $newIsActive,
        ]);

        // Mettre à jour le mot de passe uniquement si fourni
        $newPassword = $request->post('password', '');
        if ($newPassword !== '') {
            $data['password_hash'] = \kintai\Core\Auth\PasswordHasher::hash($newPassword);
        }

        $this->users->save($data);
        // Nouveau mot de passe ou compte désactivé : on révoque cookies « rester connecté » et jetons d'API
        // (les sessions déjà ouvertes tombent seules : empreinte du mot de passe / compte inactif).
        if ($newPassword !== '' || (!empty($user['is_active']) && empty($data['is_active']))) {
            $this->revoker?->revokeAllFor((int) $user['id']);
        }
        // Seul un requérant déjà Owner peut accorder ou retirer le statut Owner
        // d'un compte (y compris le sien) — sinon n'importe quel détenteur de
        // employees.update pourrait s'auto-promouvoir en postant is_admin=1.
        // Un non-Owner ne touche donc jamais au statut Owner de la cible, ni
        // dans un sens ni dans l'autre.
        if (!empty($request->getAttribute('auth_user')['is_admin'])) {
            $this->roleSync->syncOwnerRole((int) $user['id'], $newIsOwner);
        }
        $this->auditLogger->logUpdate($request, 'user.updated', 'user', (int) $user['id'], $user, $data, [], null, null);

        // L'auto-save de la page d'édition (voir user-form-autosave.js) soumet ce même
        // endpoint en AJAX à chaque changement de champ : dans ce cas on répond en JSON
        // sans rediriger, pour rester sur la page. La soumission classique (bouton
        // "Enregistrer") continue de rediriger vers la liste comme avant.
        if ($request->wantsJson()) {
            return Response::json(['success' => true]);
        }
        return Response::redirect($this->base() . '/admin/users?success=updated');
    }

    private function updateUserError(Request $request, array $user, string $error): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['success' => false, 'error' => $error], 422);
        }
        return Response::redirect($this->base() . '/admin/users/' . employee_segment($user['id']) . '/edit?error=' . $error);
    }

    public function deleteUser(Request $request): Response
    {
        $id = (int) $request->param('id');
        $this->assertCanActOnUser($request, $id, 'employees.delete');
        $this->ownerGuard->assertNotSelfUnlessOwner((int) ($request->getAttribute('auth_user')['id'] ?? 0), $id);
        $this->ownerGuard->assertCanRemoveOwner((int) ($request->getAttribute('auth_user')['id'] ?? 0), $id);
        // Anonymisation plutôt qu'effacement : l'historique (shifts, pointages, paie) reste intact, quel que
        // soit le pilote de base de données (voir UserAnonymizer).
        $this->anonymizer()->anonymize($id);
        $this->auditLogger->log($request, 'user.deleted', 'user', $id, []);
        return Response::redirect($this->base() . '/admin/users?success=deleted');
    }

    public function resetPassword(Request $request): Response
    {
        $user   = $this->users->findById((int) $request->param('id'));
        if ($user === null) {
            throw new NotFoundException(__('error_user_not_found'));
        }
        $this->assertCanActOnUser($request, (int) $user['id'], 'employees.update');

        $oldUser = $user;
        $user['password_hash'] = \kintai\Core\Auth\PasswordHasher::hash(\kintai\Core\Auth\PasswordPolicy::DEFAULT_PASSWORD);
        $this->users->save($user);
        $this->revoker?->revokeAllFor((int) $user['id']);
        $this->auditLogger->logUpdate($request, 'user.password_reset', 'user', (int) $user['id'], $oldUser, $user, [
            'email' => $user['email'] ?? null,
        ], null, null);

        return Response::redirect($this->base() . '/admin/users/' . employee_segment($user['id']) . '/edit?success=password_reset');
    }
}
