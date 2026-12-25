<?php

declare(strict_types=1);

use kintai\Bundles\Installed\CoffeeFund\Controllers\Api\ContributionController;
use kintai\Bundles\Installed\CoffeeFund\Controllers\Web\CoffeeFundController;
use kintai\Contract\Http\Middleware\ApiAuthMiddleware;
use kintai\Contract\Http\Middleware\ApiPermissionMiddleware;
use kintai\Contract\Http\Middleware\AuthMiddleware;
use kintai\Contract\Http\Middleware\PermissionMiddleware;

/** @var kintai\Contract\Http\Router $router */
/** @var kintai\Contract\Container $container */

// Both middlewares are required: without them `permission:` does nothing and the page is open to everyone.
// tests/ContractTest.php checks every route of this file.
$router->group('/coffee-fund', function ($r) {
    $r->get('', [CoffeeFundController::class, 'index'], name: 'coffee_fund.index', permission: 'coffee_fund.view');
    $r->post('', [CoffeeFundController::class, 'store'], name: 'coffee_fund.store', permission: 'coffee_fund.manage');
    $r->post('/{id}/delete', [CoffeeFundController::class, 'destroy'], name: 'coffee_fund.delete', permission: 'coffee_fund.manage');
}, middleware: [AuthMiddleware::class, PermissionMiddleware::class]);

$router->group('/api/v1/coffee-fund', function ($r) {
    $r->get('/contributions', [ContributionController::class, 'index'], name: 'api.v1.coffee_fund.contributions', permission: 'coffee_fund.view');
}, middleware: [ApiAuthMiddleware::class, ApiPermissionMiddleware::class]);
