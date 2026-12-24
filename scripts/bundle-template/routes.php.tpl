<?php

declare(strict_types=1);

use kintai\Bundles\Installed\{{Studly}}\Controllers\Web\{{Studly}}Controller;
use kintai\Contract\Http\Middleware\AuthMiddleware;
use kintai\Contract\Http\Middleware\PermissionMiddleware;

/** @var kintai\Contract\Http\Router $router */
/** @var kintai\Contract\Container $container */

// Both middlewares are required: without them `permission:` does nothing and the page is open to everyone.
// tests/ContractTest.php checks every route of this file.
$router->group('/{{slug}}', function ($r) {
    $r->get('', [{{Studly}}Controller::class, 'index'], name: '{{prefixDot}}.index', permission: '{{prefix}}.view');
}, middleware: [AuthMiddleware::class, PermissionMiddleware::class]);
