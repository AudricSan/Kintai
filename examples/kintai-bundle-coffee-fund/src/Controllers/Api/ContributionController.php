<?php

declare(strict_types=1);

namespace kintai\Bundles\Installed\CoffeeFund\Controllers\Api;

use kintai\Bundles\Installed\CoffeeFund\Repositories\ContributionRepositoryInterface;
use kintai\Contract\Auth\PermissionService;
use kintai\Contract\Http\Paginator;
use kintai\Contract\Http\Request;
use kintai\Contract\Http\Response;

final class ContributionController
{
    public function __construct(
        private readonly ContributionRepositoryInterface $contributions,
        private readonly PermissionService $permissions,
    ) {}

    /** GET /api/v1/coffee-fund/contributions?page=1&limit=20 */
    public function index(Request $request): Response
    {
        [$page, $limit] = Paginator::params($request);

        // The API has no managed_store_ids: keep only the rows of the stores this user may see.
        $rows = $this->permissions->restrictToScope(
            $request->getAttribute('auth_user') ?? [],
            'coffee_fund.view',
            $this->contributions->forStores(null),
        );

        return Response::json(Paginator::paginate($rows, $page, $limit));
    }
}
