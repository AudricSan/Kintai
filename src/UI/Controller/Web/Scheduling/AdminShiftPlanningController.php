<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Scheduling;

use kintai\Core\Auth\PermissionService;
use kintai\Core\Exceptions\ForbiddenException;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\ShiftServiceInterface;
use kintai\Core\Services\WeekRange;
use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\UI\ViewRenderer;

/** Vues du planning des gérants : calendrier mensuel, timeline et impression de la timeline. */
final class AdminShiftPlanningController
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
        private readonly ShiftServiceInterface $shiftService,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * GET /admin/shifts/calendar — vue calendrier mensuel.
     * Paramètres : month (YYYY-MM), u[] (filtre user IDs), store_id
     */
    public function shiftsCalendar(Request $request): Response
    {
        $managedIds = $this->managedIds($request);

        // Mois affiché
        $monthParam = (string) ($request->query('month') ?? date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            $monthParam = date('Y-m');
        }
        [$year, $month] = array_map('intval', explode('-', $monthParam));
        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEnd   = date('Y-m-t', strtotime($monthStart));
        $prevMonth  = date('Y-m', strtotime($monthStart . ' -1 month'));
        $nextMonth  = date('Y-m', strtotime($monthStart . ' +1 month'));
        $monthLabel = month_label($monthStart);

        // Tous les membres accessibles (avec leur couleur)
        $allMembers  = [];
        $membersMap  = []; // uid → user row
        $usersColour = []; // uid → color
        foreach ($this->availableStores($managedIds) as $store) {
            foreach ($this->storeUsers->findByStore((int) $store['id']) as $m) {
                $uid = (int) $m['user_id'];
                if (isset($membersMap[$uid])) { continue; }
                $u = $this->users->findById($uid);
                if (!$u || !empty($u['deleted_at']) || (int) ($u['is_active'] ?? 1) !== 1) { continue; }
                $membersMap[$uid]  = $u;
                $usersColour[$uid] = $u['color'] ?? '#6366f1';
                $allMembers[]      = $u;
            }
        }
        usort($allMembers, fn($a, $b) => strcmp(
            strtolower($a['display_name'] ?? $a['email'] ?? ''),
            strtolower($b['display_name'] ?? $b['email'] ?? '')
        ));

        // Filtre utilisateurs (GET u[]), limité aux membres accessibles. Un filtre qui n'en retient aucun affiche
        // un calendrier vide, pas celui de tout le monde.
        $requestedUids = array_map('intval', (array) ($request->query('u') ?? []));
        $filterUids    = array_values(array_intersect($requestedUids, array_keys($membersMap)));
        $activeUids    = $requestedUids !== [] ? $filterUids : array_keys($membersMap);

        // Store filter (optionnel)
        $filterStoreId = (int) ($request->query('store_id') ?? 0);
        $storesMap     = [];
        foreach ($this->availableStores($managedIds) as $s) {
            $storesMap[(int) $s['id']] = $s['name'] ?? '';
        }
        if (!isset($storesMap[$filterStoreId])) {
            $filterStoreId = 0;
        }

        // Jour de début de semaine (paramètre du store sélectionné ou premier accessible)
        $wsdStore     = $filterStoreId > 0
            ? $this->stores->findById($filterStoreId)
            : ($this->availableStores($managedIds)[0] ?? null);
        $weekStartDay = max(1, min(7, (int) ($wsdStore['week_start_day'] ?? 1)));

        // Charger les shifts du mois pour les utilisateurs actifs via le service
        $shiftsByDate = $this->shiftService->getCalendarData($activeUids, $monthStart, $monthEnd, $filterStoreId);
        if ($managedIds !== null) {
            // Un membre partagé peut aussi travailler dans un store que l'utilisateur ne gère pas.
            $shiftsByDate = array_filter(array_map(
                static fn(array $shifts): array => array_values(array_filter(
                    $shifts,
                    static fn(array $s): bool => in_array((int) ($s['store_id'] ?? 0), $managedIds, true)
                )),
                $shiftsByDate
            ));
        }

        // Congés approuvés du mois pour les utilisateurs actifs
        $timeoffByDate = $this->shiftService->getTimeoffForCalendar($activeUids, $monthStart, $monthEnd);

        // Types de shift
        $typesMap = $this->shiftService->getShiftTypesMap();

        return Response::html($this->view->render('scheduling.shifts-calendar', [
            'title'         => 'Calendrier',
            'year'          => $year,
            'month'         => $month,
            'month_label'   => $monthLabel,
            'month_start'   => $monthStart,
            'month_end'     => $monthEnd,
            'prev_month'    => $prevMonth,
            'next_month'    => $nextMonth,
            'today'         => date('Y-m-d'),
            'shifts_by_date' => $shiftsByDate,
            'timeoff_by_date' => $timeoffByDate,
            'all_members'   => $allMembers,
            'members_map'   => $membersMap,
            'users_colour'  => $usersColour,
            'filter_uids'   => $filterUids,
            'types_map'     => $typesMap,
            'stores_map'    => $storesMap,
            'filter_store_id' => $filterStoreId,
            'week_start_day'  => $weekStartDay,
            'is_manager_view' => true,
        ], 'layout.app'));
    }

    /**
     * GET /admin/shifts/timeline — vue Timeline pour les managers/admins.
     * Paramètres : store_id, start (Y-m-d), view (week|3days)
     */
    public function shiftsTimeline(Request $request): Response
    {
        $managedIds    = $this->managedIds($request);
        $window        = $this->timelineWindow($request, $managedIds);
        $firstDay      = $window['days'][0];
        $numDays       = count($window['days']);
        $filterStoreId = $window['store_id'];
        $memberIds     = $window['member_ids'];

        // Types de shifts (tous les stores gérés)
        $typesMap     = [];
        $typeStoreIds = [];
        foreach ($this->shiftTypesForManaged($managedIds) as $t) {
            $tid = (int) $t['id'];
            $typesMap[$tid]     = $t;
            $typeStoreIds[$tid] = $this->shiftTypes->getStoreIds($tid);
        }

        // Taux horaires et devise
        $ratesMap    = [];
        $currencyMap = [];
        $storeObj    = $filterStoreId > 0 ? $window['store'] : null;
        $currency      = strtoupper(trim($storeObj['currency'] ?? 'JPY'));
        $currencyStyle = store_currency_style($storeObj);
        foreach ($memberIds as $uid) {
            $currencyMap[$uid] = $currency;
            foreach ($this->userRates->findByUser($uid) as $r) {
                $ratesMap[$uid][(int) $r['shift_type_id']] = (float) $r['hourly_rate'];
            }
        }

        // ID de l'utilisateur courant (pour highlight éventuel)
        $authUser = $request->getAttribute('auth_user');
        $myUserId = (int) ($authUser['id'] ?? 0);

        // Peut gérer les shifts du store affiché (Owner, ou RBAC accordant shifts.update sur ce
        // store) — la vue défaut à true si cette clé n'est pas fournie (usage historique en dehors
        // de ce contrôleur), donc omettre ce calcul exposait le bouton import/création et le détail
        // des taux horaires à n'importe quel viewer, y compris un simple employé (shifts.view seul).
        $canManage = !empty($authUser['is_admin'])
            || $this->permissions->can($authUser, 'shifts.update', $filterStoreId > 0 ? $filterStoreId : null);

        // Paramètres de planification du store (pour les alertes timeline)
        $storeSettings = [
            'min_staff_per_day'    => (int) ($storeObj['min_staff_per_day']    ?? 0),
            'min_shift_minutes'    => (int) ($storeObj['min_shift_minutes']    ?? 0),
            'max_shift_minutes'    => (int) ($storeObj['max_shift_minutes']    ?? 0),
            'low_staff_hour_start' => (int) ($storeObj['low_staff_hour_start'] ?? -1),
            'low_staff_hour_end'   => (int) ($storeObj['low_staff_hour_end']   ?? -1),
        ];

        return Response::html($this->view->render('scheduling.shifts-timeline', [
            'title'               => 'Planning — Timeline',
            'days'                => $window['days'],
            'period_mode'         => $window['view_mode'],
            'prev_start'          => $firstDay->modify("-{$numDays} days")->format('Y-m-d'),
            'next_start'          => $firstDay->modify("+{$numDays} days")->format('Y-m-d'),
            'shifts_by_date_user' => $this->shiftsByDateAndUser($filterStoreId, $window['days']),
            'all_user_ids'        => $memberIds,
            'users_map'           => $window['users_map'],
            'user_color_map'      => $this->userColors(),
            'types_map'           => $typesMap,
            'type_store_ids'      => $typeStoreIds,
            'rates_map'           => $ratesMap,
            'currency_map'        => $currencyMap,
            'currency_symbol_style' => $currencyStyle,
            'filter_store_id'     => $filterStoreId,
            'stores_map'          => $window['stores_map'],
            'available_stores'    => $window['stores'],
            'today'               => date('Y-m-d'),
            'my_user_id'          => $myUserId,
            'can_manage'          => $canManage,
            'store_settings'      => $storeSettings,
            'week_start_day'      => $window['week_start_day'],
            'all_users'           => array_values(array_filter($this->users->findAll(), fn($u) => empty($u['deleted_at']))),
            'all_stores'          => $window['stores'],
            'all_types'           => $this->shiftTypesForManaged($managedIds),
        ], 'layout.app'));
    }

    /**
     * GET /admin/shifts/timeline/print — Document d'impression autonome de la timeline.
     * Accepte les mêmes paramètres que shiftsTimeline (store_id, start, view).
     */
    public function shiftsTimelinePrint(Request $request): Response
    {
        $managedIds = $this->managedIds($request);
        $window     = $this->timelineWindow($request, $managedIds);

        $typesMap = [];
        foreach ($this->shiftTypesForManaged($managedIds) as $t) {
            $typesMap[(int) $t['id']] = $t;
        }

        return Response::html($this->view->render('scheduling.shifts-timeline-print', [
            'days'                => $window['days'],
            'period_mode'         => $window['view_mode'],
            'shifts_by_date_user' => $this->shiftsByDateAndUser($window['store_id'], $window['days']),
            'all_user_ids'        => $window['member_ids'],
            'users_map'           => $window['users_map'],
            'user_color_map'      => $this->userColors(),
            'types_map'           => $typesMap,
            'filter_store_id'     => $window['store_id'],
            'stores_map'          => $window['stores_map'],
            'today'               => date('Y-m-d'),
            'autoprint'           => $request->query('autoprint') === '1',
            'showLegend'          => $request->query('legend') === '1',
        ]));
    }

    /**
     * Période, magasin et membres affichés par la timeline et par son impression, d'après les paramètres store_id,
     * start (Y-m-d) et view (week|3days).
     *
     * @param int[]|null $managedIds
     * @return array{view_mode: string, days: non-empty-list<\DateTimeImmutable>, stores: array, stores_map: array<int, string>, store_id: int, store: ?array, week_start_day: int, users_map: array<int, string>, member_ids: list<int>}
     */
    private function timelineWindow(Request $request, ?array $managedIds): array
    {
        $viewMode = $request->query('view') ?? 'week';
        if (!in_array($viewMode, ['week', '3days'], true)) { $viewMode = 'week'; }

        $today      = date('Y-m-d');
        $startParam = (string) ($request->query('start') ?? $today);
        try {
            $anchor = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startParam)
                ? new \DateTimeImmutable($startParam)
                : new \DateTimeImmutable($today);
        } catch (\Throwable) {
            $anchor = new \DateTimeImmutable($today);
        }

        // Magasin sélectionné (par défaut : le premier accessible)
        $stores  = $this->availableStores($managedIds);
        $storeId = (int) ($request->query('store_id') ?? 0);
        if ($storeId === 0 && !empty($stores)) {
            $storeId = (int) $stores[0]['id'];
        }
        if ($storeId > 0) {
            try {
                $this->assertStoreAccess($request, $storeId);
            } catch (ForbiddenException) {
                $storeId = 0;
            }
        }

        // La semaine commence le jour réglé sur le magasin.
        $store        = $storeId > 0 ? $this->stores->findById($storeId) : ($stores[0] ?? null);
        $weekStartDay = max(1, min(7, (int) ($store['week_start_day'] ?? 1)));
        $firstDay     = $viewMode === 'week' ? WeekRange::firstDay($anchor, $weekStartDay) : $anchor;
        $numDays      = $viewMode === 'week' ? 7 : 3;

        // Membres triés par nom (comptes supprimés ou désactivés écartés : plus de « #90 » sans nom)
        $usersMap  = $this->buildUsersMap();
        $memberIds = $storeId > 0 ? $this->activeMemberIds($storeId) : [];
        usort($memberIds, fn($a, $b) => strcmp($usersMap[$a] ?? '', $usersMap[$b] ?? ''));

        return [
            'view_mode'      => $viewMode,
            'days'           => array_map(fn($i) => $firstDay->modify("+$i days"), range(0, $numDays - 1)),
            'stores'         => $stores,
            'stores_map'     => $this->buildStoresMap($managedIds),
            'store_id'       => $storeId,
            'store'          => $store,
            'week_start_day' => $weekStartDay,
            'users_map'      => $usersMap,
            'member_ids'     => $memberIds,
        ];
    }

    /**
     * @param non-empty-list<\DateTimeImmutable> $days
     * @return array<string, array<int, list<array>>> date => id employé => shifts
     */
    private function shiftsByDateAndUser(int $storeId, array $days): array
    {
        if ($storeId <= 0) {
            return [];
        }
        $from   = $days[0]->format('Y-m-d');
        $to     = $days[count($days) - 1]->format('Y-m-d');
        $byDate = [];
        foreach ($this->shifts->findByStore($storeId) as $s) {
            $date = $s['shift_date'] ?? '';
            if ($date < $from || $date > $to) { continue; }
            $byDate[$date][(int) ($s['user_id'] ?? 0)][] = $s;
        }

        return $byDate;
    }

    /** @return array<int, ?string> id employé => couleur */
    private function userColors(): array
    {
        $colors = [];
        foreach ($this->users->findAll() as $u) {
            $colors[(int) $u['id']] = $u['color'] ?? null;
        }

        return $colors;
    }

    /** @return array<int, array> types des magasins gérés (tous si Owner) */
    private function shiftTypesForManaged(?array $managedIds): array
    {
        return $managedIds === null
            ? $this->shiftTypes->findAll()
            : $this->shiftTypes->findByStores($managedIds);
    }
}
