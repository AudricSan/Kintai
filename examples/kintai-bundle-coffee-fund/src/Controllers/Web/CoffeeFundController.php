<?php

declare(strict_types=1);

namespace kintai\Bundles\Installed\CoffeeFund\Controllers\Web;

use kintai\Bundles\Installed\CoffeeFund\Repositories\ContributionRepositoryInterface;
use kintai\Contract\Auth\PermissionService;
use kintai\Contract\Data\StoreRepositoryInterface;
use kintai\Contract\Data\UserRepositoryInterface;
use kintai\Contract\Exceptions\NotFoundException;
use kintai\Contract\Http\Concerns\HasAdminAccess;
use kintai\Contract\Http\Request;
use kintai\Contract\Http\Response;
use kintai\Contract\Services\AuditLogger;
use kintai\Contract\View\ViewRenderer;

final class CoffeeFundController
{
    use HasAdminAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly ContributionRepositoryInterface $contributions,
        private readonly StoreRepositoryInterface $stores,
        private readonly UserRepositoryInterface $users,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $auditLogger,
    ) {}

    /** GET /coffee-fund */
    public function index(Request $request): Response
    {
        // null = every store, an array = only these ones. Never write "?? []" here: it would turn "every" into "none".
        $storeIds = $this->managedIds($request);
        $user     = $request->getAttribute('auth_user') ?? [];

        $stores = [];
        foreach ($this->availableStores($storeIds) as $store) {
            $stores[(int) $store['id']] = $store + ['total' => 0.0];
        }

        $rows = [];
        foreach ($this->contributions->forStores($storeIds) as $row) {
            $storeId = (int) $row['store_id'];
            if (!isset($stores[$storeId])) {
                continue;
            }
            $stores[$storeId]['total'] += (float) $row['amount'];

            $contributor = $this->users->findById((int) $row['user_id']);
            $rows[] = $row + [
                'store'       => $stores[$storeId],
                'contributor' => trim(($contributor['first_name'] ?? '') . ' ' . ($contributor['last_name'] ?? '')),
                'can_delete'  => $this->permissions->can($user, 'coffee_fund.manage', $storeId),
            ];
        }

        return Response::html($this->view->render('coffee-fund::index', [
            'title'          => __('coffee_fund_title'),
            'stores'         => $stores,
            'manage_stores'  => array_filter($stores, fn(array $s): bool => $this->permissions->can($user, 'coffee_fund.manage', (int) $s['id'])),
            'contributions'  => $rows,
        ], 'layout.app'));
    }

    /** POST /coffee-fund */
    public function store(Request $request): Response
    {
        $storeId = (int) $request->post('store_id', 0);
        $this->assertStoreAccess($request, $storeId);

        $amount = (float) str_replace(',', '.', (string) $request->post('amount', ''));
        if ($amount <= 0 || $this->stores->findById($storeId) === null) {
            return Response::redirect(route_url('coffee_fund.index') . '?error=invalid');
        }

        $userId = (int) ($request->getAttribute('auth_user')['id'] ?? 0);
        $note   = mb_substr(trim((string) $request->post('note', '')), 0, 200);
        $saved  = $this->contributions->add([
            'store_id'   => $storeId,
            'user_id'    => $userId,
            'amount'     => $amount,
            'note'       => $note !== '' ? $note : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->auditLogger->log($request, 'coffee_fund.contribution_added', 'coffee_fund_contribution', (int) $saved['id'], ['amount' => $amount], $storeId, $userId);

        return Response::redirect(route_url('coffee_fund.index') . '?success=added');
    }

    /** POST /coffee-fund/{id}/delete */
    public function destroy(Request $request): Response
    {
        $contribution = $this->contributions->find((int) $request->param('id'));
        if ($contribution === null) {
            throw new NotFoundException(__('coffee_fund_not_found'));
        }
        // The route checks the permission. This checks that it covers the store of this very row.
        $this->assertStoreAccess($request, (int) $contribution['store_id']);

        $this->contributions->delete((int) $contribution['id']);
        $this->auditLogger->log($request, 'coffee_fund.contribution_deleted', 'coffee_fund_contribution', (int) $contribution['id'], [], (int) $contribution['store_id']);

        return Response::redirect(route_url('coffee_fund.index') . '?success=deleted');
    }
}
