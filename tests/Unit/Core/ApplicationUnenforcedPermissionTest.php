<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use Closure;
use kintai\Core\Application;
use kintai\Core\Container;
use kintai\Core\Exceptions\ForbiddenException;
use kintai\Core\Middleware\ApiAuthMiddleware;
use kintai\Core\Middleware\ApiPermissionMiddleware;
use kintai\Core\Middleware\AuthMiddleware;
use kintai\Core\Middleware\MiddlewareInterface;
use kintai\Core\Middleware\MiddlewarePipeline;
use kintai\Core\Middleware\OwnerOnlyMiddleware;
use kintai\Core\Middleware\PermissionMiddleware;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FakeOpenController
{
    public function index(Request $request): Response
    {
        return Response::html('ouvert');
    }
}

final class FakePassMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}

/**
 * « permission: » n'est qu'une déclaration, lue par PermissionMiddleware : une route qui la déclare sans les middlewares
 * qui l'appliquent était ouverte à tous. Elle est maintenant refusée.
 */
final class ApplicationUnenforcedPermissionTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SERVER = [];
    }

    private function dispatch(array $middleware, string|array|null $permission): Response
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/page', 'SCRIPT_NAME' => '/index.php'];
        $container = new Container();
        // Seule la présence des middlewares est testée ici, pas leur logique.
        foreach ([AuthMiddleware::class, PermissionMiddleware::class, ApiAuthMiddleware::class, ApiPermissionMiddleware::class, OwnerOnlyMiddleware::class] as $class) {
            $container->instance($class, new FakePassMiddleware());
        }
        $router = new Router();
        $router->get('/page', [FakeOpenController::class, 'index'], $middleware, 'page', $permission);

        $app = (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        foreach (['container' => $container, 'router' => $router, 'pipeline' => new MiddlewarePipeline($container)] as $name => $value) {
            (new \ReflectionProperty(Application::class, $name))->setValue($app, $value);
        }
        return (new \ReflectionMethod(Application::class, 'dispatch'))->invoke($app, new Request());
    }

    /** @return array<string, array{list<class-string>, string|array<string, mixed>}> */
    public static function unenforced(): array
    {
        return [
            'aucun middleware'            => [[], 'coffee.view'],
            'connexion seule'             => [[AuthMiddleware::class], 'coffee.view'],
            'permission sans connexion'   => [[PermissionMiddleware::class], 'coffee.view'],
            'permission avant connexion'  => [[PermissionMiddleware::class, AuthMiddleware::class], 'coffee.view'],
            'API sans contrôle des droits' => [[ApiAuthMiddleware::class], ['perm' => 'coffee.view', 'self' => 'user_id']],
        ];
    }

    #[DataProvider('unenforced')]
    public function testARouteWhosePermissionIsNotEnforcedIsRefused(array $middleware, string|array $permission): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatch($middleware, $permission);
    }

    /** @return array<string, array{list<class-string>, string|array<string, mixed>|null}> */
    public static function enforced(): array
    {
        return [
            'web'               => [[AuthMiddleware::class, PermissionMiddleware::class], 'coffee.view'],
            'API'               => [[ApiAuthMiddleware::class, ApiPermissionMiddleware::class], ['perm' => 'coffee.view']],
            'Owner'             => [[AuthMiddleware::class, OwnerOnlyMiddleware::class], 'coffee.view'],
            'publique déclarée' => [[], 'public'],
            'hors permissions'  => [[], null],
        ];
    }

    #[DataProvider('enforced')]
    public function testOtherRoutesAreServed(array $middleware, string|array|null $permission): void
    {
        $this->assertSame(200, $this->dispatch($middleware, $permission)->status());
    }
}
