<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Support;

use kintai\Tests\Support\RouteProtectionChecker;
use PHPUnit\Framework\TestCase;

/** Une route de bundle sans ses middlewares est ouverte à tous : le contrôle fourni aux développeurs doit le voir. */
final class RouteProtectionCheckerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kintai_routes_' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    /** @return list<string> */
    private function check(string $routes, array $open = []): array
    {
        file_put_contents($this->file, "<?php\nuse kintai\\Contract\\Http\\Middleware\\{AuthMiddleware, PermissionMiddleware, ApiAuthMiddleware, ApiPermissionMiddleware};\n" . $routes);

        return RouteProtectionChecker::violations($this->file, $open);
    }

    public function testAcceptsProtectedWebAndApiRoutes(): void
    {
        $this->assertSame([], $this->check(<<<'PHP'
$router->group('/x', fn($r) => $r->get('', ['C', 'm'], permission: 'x.view'), middleware: [AuthMiddleware::class, PermissionMiddleware::class]);
$router->group('/api/v1/x', fn($r) => $r->get('', ['C', 'm'], permission: 'x.view'), middleware: [ApiAuthMiddleware::class, ApiPermissionMiddleware::class]);
PHP));
    }

    public function testReportsAPermissionThatNoMiddlewareReads(): void
    {
        $report = $this->check("\$router->get('/x', ['C', 'm'], permission: 'x.view');");

        $this->assertCount(2, $report);
        $this->assertStringContainsString('GET /x: AuthMiddleware is missing', $report[0]);
        $this->assertStringContainsString('`permission:` is ignored', $report[1]);
    }

    public function testReportsAWebMiddlewareUsedOnAnApiRouteAndAMissingPermission(): void
    {
        $report = $this->check("\$router->get('/api/v1/x', ['C', 'm'], middleware: [AuthMiddleware::class]);");

        $this->assertStringContainsString('ApiAuthMiddleware is missing', $report[0]);
        $this->assertStringContainsString('no `permission:`', $report[1]);
    }

    public function testARouteListedAsOpenIsSkipped(): void
    {
        $this->assertSame([], $this->check("\$router->get('/x', ['C', 'm'], name: 'x.public');", ['x.public']));
    }
}
