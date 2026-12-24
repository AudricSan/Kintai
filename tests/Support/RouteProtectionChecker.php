<?php

declare(strict_types=1);

namespace kintai\Tests\Support;

use kintai\Core\Container;
use kintai\Core\Middleware\ApiAuthMiddleware;
use kintai\Core\Middleware\ApiPermissionMiddleware;
use kintai\Core\Middleware\AuthMiddleware;
use kintai\Core\Middleware\PermissionMiddleware;
use kintai\Core\Router;

/**
 * Vérifie que les routes d'un bundle sont réellement protégées. `permission:` n'est qu'une déclaration lue par
 * PermissionMiddleware : sans lui, la page est ouverte à tous et `managed_store_ids` reste null, ce que les contrôleurs
 * lisent comme « tous les magasins ». Utilisé par le ContractTest de chaque bundle.
 */
final class RouteProtectionChecker
{
    /**
     * @param list<string> $openRoutes noms des routes volontairement accessibles sans connexion
     * @return list<string> violations « MÉTHODE /chemin : raison », en anglais (lues par des développeurs externes)
     */
    public static function violations(string $routesFile, array $openRoutes = []): array
    {
        $router = new Router();
        (static function (string $file, Router $router, Container $container): void {
            require $file;
        })($routesFile, $router, new Container());

        $violations = [];
        foreach ($router->routes() as $route) {
            if ($route->name !== null && in_array($route->name, $openRoutes, true)) {
                continue;
            }
            $label = $route->method . ' ' . $route->pattern;
            $isApi = str_starts_with($route->pattern, '/api/');
            [$auth, $permission] = $isApi
                ? [ApiAuthMiddleware::class, ApiPermissionMiddleware::class]
                : [AuthMiddleware::class, PermissionMiddleware::class];

            if (!in_array($auth, $route->middleware, true)) {
                $violations[] = "$label: " . self::shortName($auth) . ' is missing, anyone can open this route without signing in';
            }
            if ($route->permission === null) {
                $violations[] = "$label: no `permission:`";
            } elseif ($route->permission !== 'public' && !in_array($permission, $route->middleware, true)) {
                $violations[] = "$label: " . self::shortName($permission) . ' is missing, `permission:` is ignored';
            }
        }

        return $violations;
    }

    private static function shortName(string $class): string
    {
        return substr((string) strrchr($class, '\\'), 1);
    }
}
