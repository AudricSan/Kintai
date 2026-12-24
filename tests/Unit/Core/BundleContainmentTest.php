<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\Application;
use kintai\Core\BundleContract\Bundle;
use kintai\Core\BundleDiscoveryService;
use kintai\Core\BundleManager;
use kintai\Core\InstalledBundleManifestStore;
use kintai\Core\Router;
use PHPUnit\Framework\TestCase;

final class FakeHealthyBundle extends Bundle
{
    public static int $booted = 0;

    public function getName(): string
    {
        return 'healthy';
    }

    public function register(): void
    {
        $this->app->router()->get('/healthy', ['Healthy', 'index'], name: 'healthy');
    }

    public function boot(): void
    {
        self::$booted++;
    }
}

final class FakeRegisterFailureBundle extends Bundle
{
    public function getName(): string
    {
        return 'register-failure';
    }

    public function register(): void
    {
        $this->app->router()->group('/broken', function (Router $r): void {
            $r->get('/page', ['Broken', 'index'], name: 'broken.page');
            throw new \TypeError('register cassé');
        }, middleware: ['BrokenMiddleware']);
    }
}

final class FakeBootFailureBundle extends Bundle
{
    public function getName(): string
    {
        return 'boot-failure';
    }

    public function register(): void
    {
        // Reprend le nom d'une route du Core : elle doit retrouver sa cible une fois le bundle écarté.
        $this->app->router()->get('/boot-failure', ['Broken', 'index'], name: 'home');
    }

    public function boot(): void
    {
        throw new \RuntimeException('boot cassé');
    }
}

/** Un bundle défaillant est écarté : il ne bloque ni le Core ni les autres bundles, et ne laisse aucune route. */
final class BundleContainmentTest extends TestCase
{
    private Router $router;
    private BundleManager $manager;

    protected function setUp(): void
    {
        FakeHealthyBundle::$booted = 0;
        $this->router = new Router();
        $this->router->get('/', ['Home', 'index'], name: 'home');

        $app = (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Application::class, 'router'))->setValue($app, $this->router);
        $this->manager = new BundleManager($app);
    }

    public function testABundleFailingToRegisterIsDiscardedWithItsRoutes(): void
    {
        $this->manager->registerBundle(FakeRegisterFailureBundle::class, 'register-failure');
        $this->manager->registerBundle(FakeHealthyBundle::class, 'healthy');
        $this->manager->boot();

        $this->assertFalse($this->manager->isActive('register-failure'));
        $this->assertTrue($this->manager->isActive('healthy'));
        $this->assertSame(1, FakeHealthyBundle::$booted);
        $this->assertNull($this->router->routeByName('broken.page'));
        $this->assertStringContainsString('register cassé', $this->manager->failures()['register-failure']);

        // Le préfixe et les middlewares du groupe interrompu ne débordent pas sur les routes suivantes.
        $healthy = $this->router->routeByName('healthy');
        $this->assertSame('/healthy', $healthy?->pattern);
        $this->assertSame([], $healthy->middleware);
    }

    public function testABundleFailingToBootIsDiscardedWithItsRoutes(): void
    {
        $this->manager->registerBundle(FakeBootFailureBundle::class, 'boot-failure');
        $this->manager->registerBundle(FakeHealthyBundle::class, 'healthy');
        $this->manager->boot();

        $this->assertFalse($this->manager->isActive('boot-failure'));
        $this->assertSame(1, FakeHealthyBundle::$booted);
        $this->assertSame(['/', '/healthy'], array_map(static fn($r) => $r->pattern, $this->router->routes()));
        $this->assertSame('/', $this->router->routeByName('home')?->pattern);
        $this->assertSame(['boot-failure'], array_keys($this->manager->failures()));
    }

    /** Une erreur de syntaxe dans la classe d'entrée : le bundle reste listé, avec la raison. */
    public function testAnUnreadableEntryClassIsReportedInsteadOfBreakingDiscovery(): void
    {
        $dir = sys_get_temp_dir() . '/kintai-broken-' . uniqid();
        $root = $dir . '/syntax-error/1.0.0';
        mkdir($root . '/src', 0777, true);
        file_put_contents($root . '/bundle.json', json_encode([
            'slug' => 'syntax-error', 'name' => 'Module cassé', 'version' => '1.0.0',
            'namespace' => 'Broken\\SyntaxError', 'entry_class' => 'Broken\\SyntaxError\\SyntaxErrorBundle',
            'kintai_contract' => '^1.0',
        ]));
        $file = $root . '/src/SyntaxErrorBundle.php';
        file_put_contents($file, "<?php\nnamespace Broken\\SyntaxError;\nfinal class {\n");
        $store = new InstalledBundleManifestStore($dir . '/installed.json');
        $store->setActiveVersion('syntax-error', '1.0.0');
        $loader = static function (string $class) use ($file): void {
            if ($class === 'Broken\\SyntaxError\\SyntaxErrorBundle') {
                require $file;
            }
        };
        spl_autoload_register($loader);

        try {
            $found = (new BundleDiscoveryService($dir . '/none', $store, $dir, '1.0.0'))->discover();
        } finally {
            spl_autoload_unregister($loader);
        }

        $this->assertSame('Module cassé', $found['syntax-error']['label']);
        $this->assertStringContainsString('SyntaxErrorBundle.php', $found['syntax-error']['load_error']);
    }
}
