<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Staff;

use kintai\Contract\Event\EmployeeCreated;
use kintai\Core\Exceptions\PlanLimitExceededException;
use kintai\Core\Extension\Events;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Routing\EmployeeRouteBinder;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\PlanLimitService;
use kintai\Core\Services\RoleAssignmentSyncService;
use kintai\Core\Services\UserDisplayName;
use kintai\Core\Validation\ColorRule;
use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\UI\ViewRenderer;

/** Création d'un employé : formulaire complet, et création rapide depuis l'aperçu d'un import Excel. */
final class AdminUserCreateController
{
    use HasAdminAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly UserRepositoryInterface $users,
        private readonly StoreRepositoryInterface $stores,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly AuditLogger $auditLogger,
        private readonly RoleAssignmentSyncService $roleSync,
        private readonly PlanLimitService $planLimits,
        // Optionnel pour les tests qui construisent le contrôleur à la main.
        private readonly ?Events $events = null,
    ) {}

    /** Annonce des événements aux bundles (contrat 1.13) : celle de la requête courante, sauf si un test en fournit une. */
    private function events(): Events
    {
        return $this->events ?? Events::current();
    }

    public function createUser(Request $request): Response
    {
        return Response::html($this->view->render('staff.users-form', [
            'title'                 => 'Nouvel utilisateur',
            'mode'                  => 'create',
            'user'                  => [],
            'all_stores'            => $this->availableStores($this->managedIds($request)),
            'all_roles'             => $this->roleSync->allRoles(),
            'default_store_role_id' => (int) ($this->roleSync->defaultStoreRole()['id'] ?? 0),
        ], 'layout.app'));
    }

    public function storeUser(Request $request): Response
    {
        ColorRule::assert($request->post('color', '#3B82F6'));
        try {
            $this->planLimits->assertCanCreateEmployee();
        } catch (PlanLimitExceededException) {
            return Response::redirect($this->base() . '/admin/users/create?error=plan_limit_employees');
        }

        $email = trim($request->post('email', ''));
        if ($email !== '' && $this->users->findByEmail($email) !== null) {
            return Response::redirect($this->base() . '/admin/users/create?error=email_taken');
        }

        if (trim($request->post('last_name', '')) === '' || trim($request->post('first_name', '')) === '') {
            return Response::redirect($this->base() . '/admin/users/create?error=name_required');
        }

        if (trim($request->post('furigana_last_name', '')) === '' || trim($request->post('furigana_first_name', '')) === '') {
            return Response::redirect($this->base() . '/admin/users/create?error=furigana_required');
        }

        $password = $request->post('password', '');
        $empCode  = strtoupper(trim($request->post('employee_code', ''))) ?: null;
        if ($empCode !== null && !EmployeeRouteBinder::isValidCode($empCode)) {
            return Response::redirect($this->base() . '/admin/users/create?error=employee_code_invalid_url');
        }
        // Code déjà pris : sans ce contrôle, la contrainte unique de la base donnait une erreur 500.
        if ($empCode !== null && $this->users->findByEmployeeCode($empCode) !== null) {
            return Response::redirect($this->base() . '/admin/users/create?error=employee_code_taken');
        }
        if ($password === '') {
            // Mot de passe par défaut « 0000 », comme l'API et la réinitialisation : signalé comme à changer (rappel à
            // chaque connexion, pas de jeton API). Avant : nom+prénom+code employé, devinable par n'importe quel collègue
            // et jamais signalé.
            $password = \kintai\Core\Auth\PasswordPolicy::DEFAULT_PASSWORD;
        }

        // Un seul sélecteur "Rôle" (Owner + rôles par store) remplace l'ancien
        // couple "Rôle global" (is_admin) / "Rôle dans le store" (store_role_id).
        // Seul un requérant déjà Owner peut créer un compte Owner : sinon un
        // simple détenteur de employees.create pourrait s'auto-élever en
        // sélectionnant le rôle système dans ce formulaire.
        $isRequesterOwner = !empty($request->getAttribute('auth_user')['is_admin']);
        $selectedRole = $this->roleSync->findRole((int) $request->post('role_id', 0));
        $isOwner      = $isRequesterOwner && $selectedRole !== null && !empty($selectedRole['is_system']);

        $saved    = $this->users->save([
            // Vide : « Nom Prénom » (UserDisplayName).
            'display_name'       => UserDisplayName::resolve($request->post('display_name', ''), $request->post('first_name', ''), $request->post('last_name', '')),
            'first_name'         => $request->post('first_name', ''),
            'last_name'          => $request->post('last_name', ''),
            'email'              => $request->post('email', ''),
            'phone'              => $request->post('phone', '') ?: null,
            'mobile_phone'       => $request->post('mobile_phone', '') ?: null,
            'furigana_last_name'  => $request->post('furigana_last_name', '') ?: null,
            'furigana_first_name' => $request->post('furigana_first_name', '') ?: null,
            'gender'             => $request->post('gender', '') ?: null,
            'tax_classification' => $request->post('tax_classification', '') ?: null,
            'birth_date'         => $request->post('birth_date', '') ?: null,
            'education'          => $request->post('education', '') ?: null,
            'postal_code'        => $request->post('postal_code', '') ?: null,
            'address'            => $request->post('address', '') ?: null,
            'guarantor_name'     => $request->post('guarantor_name', '') ?: null,
            'guarantor_phone'    => $request->post('guarantor_phone', '') ?: null,
            'color'              => $request->post('color', '#3B82F6'),
            'employee_code'      => $empCode,
            'password_hash'      => \kintai\Core\Auth\PasswordHasher::hash($password),
            'is_active'          => 1,
        ]);
        $this->roleSync->syncOwnerRole((int) ($saved['id'] ?? 0), $isOwner);

        // Affecter au magasin si sélectionné
        $storeId = (int) $request->post('store_id', 0);
        if ($storeId > 0 && !empty($saved['id'])) {
            $this->assertStoreAccess($request, $storeId);
            // Owner : pas de rôle par store à synchroniser, l'affectation globale suffit.
            $role = $isOwner ? null : ($selectedRole ?? $this->roleSync->defaultStoreRole());
            $membership = $this->storeUsers->save([
                'store_id' => $storeId,
                'user_id'  => (int) $saved['id'],
            ]);
            if ($role !== null) {
                $this->roleSync->syncStoreRoleById((int) $saved['id'], $storeId, (int) $role['id']);
            }
        }

        if (!empty($saved['id'])) {
            $this->events()->dispatch(new EmployeeCreated($saved, $storeId > 0 ? $storeId : null, self::authUserId($request), 'form'));
        }

        $this->auditLogger->log($request, 'user.created', 'user', (int) ($saved['id'] ?? 0), [
            'email' => $request->post('email', ''),
        ]);
        return Response::redirect($this->base() . '/admin/users?success=created');
    }

    /**
     * Création rapide d'un utilisateur depuis la prévisualisation d'import Excel.
     * Retourne JSON {success, user: {id, name}} ou {success: false, error}.
     */
    public function quickCreateUser(Request $request): Response
    {
        try {
            $this->planLimits->assertCanCreateEmployee();
        } catch (PlanLimitExceededException) {
            return Response::json(['success' => false, 'error' => 'plan_limit_employees'], 403);
        }

        $displayName = trim($request->post('display_name', ''));
        $firstName   = trim($request->post('first_name', ''));
        $lastName    = trim($request->post('last_name', ''));
        $email       = trim($request->post('email', ''));
        $phone       = trim($request->post('phone', '')) ?: null;
        $empCode     = strtoupper(trim($request->post('employee_code', ''))) ?: null;
        $password    = $request->post('password', '');
        $color       = $request->post('color', '#3B82F6');
        ColorRule::assert($color);
        // Seul un requérant déjà Owner peut créer un autre compte Owner (voir
        // storeUser()/updateUser() pour la même garde).
        $isAdmin     = !empty($request->getAttribute('auth_user')['is_admin']) && $request->post('is_admin') === '1';
        $storeId     = (int) $request->post('store_id', 0);
        $storeRoleId = (int) $request->post('store_role_id', 0);

        if ($lastName === '' || $firstName === '') {
            return Response::json(['success' => false, 'error' => 'name_required'], 422);
        }

        $furiganaLastName  = trim($request->post('furigana_last_name', ''));
        $furiganaFirstName = trim($request->post('furigana_first_name', ''));
        if ($furiganaLastName === '' || $furiganaFirstName === '') {
            return Response::json(['success' => false, 'error' => 'furigana_required'], 422);
        }

        $displayName = UserDisplayName::resolve($displayName, $firstName, $lastName);

        if ($email === '') {
            // Générer un email unique @kintai.local
            $base = mb_strtolower($firstName . '.' . $lastName);
            $base = preg_replace('/[^a-z0-9.]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base));
            $base = trim($base, '.');
            if ($base === '') { $base = 'user'; }
            $email   = $base . '@kintai.local';
            $attempt = 0;
            while ($this->users->findByEmail($email) !== null) {
                $attempt++;
                $email = $base . $attempt . '@kintai.local';
                if ($attempt > 99) { break; }
            }
        } elseif ($this->users->findByEmail($email) !== null) {
            // Email fourni explicitement (pas auto-généré) : évite un crash SQL
            // (contrainte unique) si l'employé existe déjà sous un autre nom Excel
            // non reconnu par le matching de l'import.
            return Response::json(['success' => false, 'error' => 'email_taken'], 409);
        }

        // Vérifier unicité du code employé si fourni
        if ($empCode !== null && !EmployeeRouteBinder::isValidCode($empCode)) {
            return Response::json(['success' => false, 'error' => 'employee_code_invalid_url'], 422);
        }
        if ($empCode !== null && $this->users->findByEmployeeCode($empCode) !== null) {
            return Response::json(['success' => false, 'error' => 'employee_code_taken'], 409);
        }

        if ($password === '') {
            // Même règle que le formulaire : « 0000 », signalé comme à changer.
            $password = \kintai\Core\Auth\PasswordPolicy::DEFAULT_PASSWORD;
        }

        $saved = $this->users->save([
            'display_name'  => $displayName,
            'first_name'    => $firstName,
            'last_name'     => $lastName,
            'email'         => $email,
            'phone'         => $phone,
            'mobile_phone'  => $request->post('mobile_phone', '') ?: null,
            'furigana_last_name'  => $furiganaLastName,
            'furigana_first_name' => $furiganaFirstName,
            'gender'        => $request->post('gender', '') ?: null,
            'birth_date'    => $request->post('birth_date', '') ?: null,
            'education'     => $request->post('education', '') ?: null,
            'postal_code'   => $request->post('postal_code', '') ?: null,
            'address'       => $request->post('address', '') ?: null,
            'employee_code' => $empCode,
            'password_hash' => \kintai\Core\Auth\PasswordHasher::hash($password),
            'is_active'     => 1,
            'color'         => $color,
        ]);

        if (empty($saved['id'])) {
            return Response::json(['success' => false, 'error' => __('error_creation_failed')], 500);
        }
        $this->roleSync->syncOwnerRole((int) $saved['id'], $isAdmin);

        if ($storeId > 0) {
            $this->assertStoreAccess($request, $storeId);
            $role = $this->roleSync->findAssignableRole($storeRoleId) ?? $this->roleSync->defaultStoreRole();
            $this->storeUsers->save([
                'store_id' => $storeId,
                'user_id'  => (int) $saved['id'],
            ]);
            if ($role !== null) {
                $this->roleSync->syncStoreRoleById((int) $saved['id'], $storeId, (int) $role['id']);
            }
        }

        $this->events()->dispatch(new EmployeeCreated($saved, $storeId > 0 ? $storeId : null, self::authUserId($request), 'excel_import'));

        $this->auditLogger->log($request, 'user.created', 'user', (int) $saved['id'], [
            'email'  => $email,
            'source' => 'excel_import',
        ]);

        return Response::json([
            'success' => true,
            'user'    => ['id' => (int) $saved['id'], 'name' => $displayName],
        ]);
    }

    /** Identifiant de l'utilisateur connecté, null si inconnu. */
    private static function authUserId(Request $request): ?int
    {
        $id = (int) ($request->getAttribute('auth_user')['id'] ?? 0);
        return $id > 0 ? $id : null;
    }
}
