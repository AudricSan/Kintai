<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\Auth\AuthService;
use kintai\Core\Container;
use kintai\Core\Exceptions\ServiceUnavailableException;
use kintai\Core\Middleware\MaintenanceModeMiddleware;
use kintai\Core\Repositories\AppSettingsRepositoryInterface;
use kintai\Core\Repositories\RememberTokenRepositoryInterface;
use kintai\Core\Repositories\RoleAssignmentRepositoryInterface;
use kintai\Core\Repositories\RoleRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AppSettingsService;
use kintai\Core\Services\DataMaintenanceLock;
use PHPUnit\Framework\TestCase;

final class MaintenanceModeMiddlewareTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['auth_user_id']);
        if (isset($this->lockDir) && is_dir($this->lockDir)) {
            array_map('unlink', glob($this->lockDir . '/*') ?: []);
            rmdir($this->lockDir);
        }
    }

    private string $lockDir;

    /**
     * Middleware lié à un verrou isolé dans un dossier temporaire (jamais le vrai storage/).
     *
     * @return array{0: MaintenanceModeMiddleware, 1: DataMaintenanceLock}
     */
    private function middlewareWithLock(): array
    {
        $this->lockDir = sys_get_temp_dir() . '/kintai_mwlock_test_' . bin2hex(random_bytes(4));
        mkdir($this->lockDir, 0775, true);
        $lock = new DataMaintenanceLock($this->lockDir . '/data-maintenance.lock');

        return [new MaintenanceModeMiddleware($this->container, $lock), $lock];
    }

    private function makeRequest(string $uri, string $method = 'GET'): Request
    {
        $_SERVER = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI'    => $uri,
            'SCRIPT_NAME'    => '/index.php',
        ];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_FILES = [];

        return new Request();
    }

    private function bindSettings(array $stored): void
    {
        $repo = $this->createStub(AppSettingsRepositoryInterface::class);
        $repo->method('all')->willReturn($stored);
        $this->container->instance(AppSettingsService::class, new AppSettingsService($repo));
    }

    private function bindAuth(?array $user): void
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findById')->willReturn($user);
        $storeUsers = $this->createStub(StoreUserRepositoryInterface::class);
        $stores = $this->createStub(StoreRepositoryInterface::class);

        // AuthService::isAdmin() lit désormais role_assignments : on simule une
        // affectation au rôle système (Owner) quand le user de test porte
        // is_admin=1, pour préserver l'intention de chaque test existant.
        $roles = $this->createStub(RoleRepositoryInterface::class);
        $roleAssignments = $this->createStub(RoleAssignmentRepositoryInterface::class);
        if ($user !== null && !empty($user['is_admin'])) {
            $roles->method('findById')->willReturn(['id' => 1, 'is_system' => 1]);
            $roleAssignments->method('findByUser')->willReturn([
                ['id' => 1, 'user_id' => $user['id'], 'role_id' => 1, 'scope_type' => 'global', 'scope_id' => null],
            ]);
        } else {
            $roleAssignments->method('findByUser')->willReturn([]);
        }

        $this->container->instance(AuthService::class, new AuthService($users, $storeUsers, $stores, $roles, $roleAssignments, $this->createStub(RememberTokenRepositoryInterface::class)));

        if ($user !== null) {
            $_SESSION['auth_user_id'] = $user['id'];
        }
    }

    private function noop(): \Closure
    {
        return fn(Request $req) => Response::json(['ok' => true]);
    }

    public function testPassesThroughWhenMaintenanceDisabled(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '0']);
        $this->bindAuth(null);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $response = $middleware->handle($this->makeRequest('/'), $this->noop());

        $this->assertSame(200, $response->status());
    }

    public function testAdminAlwaysPassesThrough(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '1']);
        $this->bindAuth(['id' => 1, 'is_admin' => 1]);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $response = $middleware->handle($this->makeRequest('/admin/stores'), $this->noop());

        $this->assertSame(200, $response->status());
    }

    public function testAnonymousCanReachLoginPage(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '1']);
        $this->bindAuth(null);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $response = $middleware->handle($this->makeRequest('/login'), $this->noop());

        $this->assertSame(200, $response->status());
    }

    public function testAnonymousBlockedOnOtherPagesWithCustomMessage(): void
    {
        $this->bindSettings([
            'maintenance_mode_enabled' => '1',
            'maintenance_message'      => 'Retour dans 10 minutes.',
        ]);
        $this->bindAuth(null);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $this->expectException(ServiceUnavailableException::class);
        $this->expectExceptionMessage('Retour dans 10 minutes.');
        $middleware->handle($this->makeRequest('/'), $this->noop());
    }

    public function testApiRequestsBypassMaintenance(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '1']);
        $this->bindAuth(null);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $response = $middleware->handle($this->makeRequest('/api/v1/ping'), $this->noop());

        $this->assertSame(200, $response->status());
    }

    public function testCronRequestsBypassMaintenance(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '1']);
        $this->bindAuth(null);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $response = $middleware->handle($this->makeRequest('/cron/run/backup'), $this->noop());

        $this->assertSame(200, $response->status());
    }

    public function testFailsOpenWhenSettingsResolutionThrows(): void
    {
        $this->container->bind(AppSettingsService::class, function (): AppSettingsService {
            throw new \RuntimeException('table absente');
        });
        $this->bindAuth(null);
        $middleware = new MaintenanceModeMiddleware($this->container);

        $response = $middleware->handle($this->makeRequest('/'), $this->noop());

        $this->assertSame(200, $response->status());
    }


    // -------------------------------------------------------------------------
    // Verrou fichier (restauration / réinitialisation) : ferme tout, indépendamment de la base
    // -------------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function lockedUris(): array
    {
        return [
            'page'  => ['/'],
            'login' => ['/login'],
            'api'   => ['/api/v1/shifts'],
            'cron'  => ['/cron/run/backup'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lockedUris')]
    public function testHeldLockReturns503EverywhereEvenWithMaintenanceDisabled(string $uri): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '0']);
        $this->bindAuth(null);
        [$middleware, $lock] = $this->middlewareWithLock();
        $lock->acquire('restore');

        try {
            $middleware->handle($this->makeRequest($uri), $this->noop());
            $this->fail('Une ServiceUnavailableException était attendue');
        } catch (ServiceUnavailableException $e) {
            $this->assertSame(503, $e->statusCode);
            $this->assertSame('Retry-After', array_key_first($e->headers));
        }
    }

    public function testHeldLockBlocksTheOwnerToo(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '1']);
        $this->bindAuth(['id' => 1, 'is_admin' => 1]);
        [$middleware, $lock] = $this->middlewareWithLock();
        $lock->acquire('reset-factory');

        $this->expectException(ServiceUnavailableException::class);
        $middleware->handle($this->makeRequest('/admin/backup'), $this->noop());
    }

    public function testHeldLockBlocksEvenWhenTheDatabaseIsUnavailable(): void
    {
        // Sans verrou, ce cas laisse tout passer (fail open) ; avec le verrou, la base n'est même pas consultée.
        $this->container->bind(AppSettingsService::class, function (): AppSettingsService {
            throw new \RuntimeException('table absente');
        });
        $this->bindAuth(null);
        [$middleware, $lock] = $this->middlewareWithLock();
        $lock->acquire('restore');

        $this->expectException(ServiceUnavailableException::class);
        $middleware->handle($this->makeRequest('/api/v1/ping'), $this->noop());
    }

    public function testHeldLockIgnoresTheMaintenanceSettingStoredInTheReplacedDatabase(): void
    {
        // Base restaurée avec maintenance désactivée et Owner connecté : le verrou ferme quand même.
        $this->bindSettings(['maintenance_mode_enabled' => '0']);
        $this->bindAuth(['id' => 1, 'is_admin' => 1]);
        [$middleware, $lock] = $this->middlewareWithLock();
        $lock->acquire('restore');

        $this->expectException(ServiceUnavailableException::class);
        $middleware->handle($this->makeRequest('/'), $this->noop());
    }

    public function testStaleLockIsIgnored(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '0']);
        $this->bindAuth(null);
        [$middleware] = $this->middlewareWithLock();
        file_put_contents(
            $this->lockDir . '/data-maintenance.lock',
            json_encode(['acquired_at' => time() - DataMaintenanceLock::STALE_AFTER - 1, 'reason' => 'restore'])
        );

        $response = $middleware->handle($this->makeRequest('/api/v1/ping'), $this->noop());

        $this->assertSame(200, $response->status());
    }

    public function testReleasedLockLetsRequestsThroughAgain(): void
    {
        $this->bindSettings(['maintenance_mode_enabled' => '0']);
        $this->bindAuth(null);
        [$middleware, $lock] = $this->middlewareWithLock();
        $lock->acquire('restore');
        $lock->release();

        $this->assertSame(200, $middleware->handle($this->makeRequest('/'), $this->noop())->status());
    }
}
