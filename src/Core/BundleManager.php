<?php

declare(strict_types=1);

namespace kintai\Core;

use kintai\Core\BundleContract\Bundle;
use kintai\Core\Services\Log;

final class BundleManager
{
    private Application $app;
    /** @var Bundle[] */
    private array $bundles = [];

    /** @var array<string, string> slug => erreur, pour les bundles écartés à l'enregistrement ou au démarrage */
    private array $failures = [];

    /** @var array<string, string> classe => slug d'installation */
    private array $slugs = [];

    /** @var array<string, string> classe => version installée (bundles installés uniquement) */
    private array $versions = [];

    /** @var array<string, list<Route>> classe => routes ajoutées par le bundle */
    private array $routes = [];

    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    /**
     * Un bundle qui lève une erreur est écarté avec ses routes : il ne bloque ni le Core ni les autres bundles. La
     * raison est journalisée et affichée dans /admin/bundles (voir failures()).
     *
     * $installedVersion (bundle installé uniquement) permet de le mettre en quarantaine si son chargement provoque une
     * erreur fatale, voir BundleQuarantine.
     */
    public function registerBundle(string $bundleClass, ?string $slug = null, ?string $installedVersion = null): void
    {
        if (isset($this->bundles[$bundleClass])) {
            return;
        }

        $this->slugs[$bundleClass] = $slug ?? $bundleClass;
        if ($installedVersion !== null) {
            $this->versions[$bundleClass] = $installedVersion;
        }
        $this->guard($bundleClass, function () use ($bundleClass): void {
            $bundle = new $bundleClass($this->app);
            $bundle->register();
            $this->bundles[$bundleClass] = $bundle;
        });
    }

    public function boot(): void
    {
        foreach ($this->bundles as $class => $bundle) {
            $this->guard($class, $bundle->boot(...));
        }
    }

    /**
     * Bundles activés mais écartés parce qu'ils ont levé une erreur.
     *
     * @return array<string, string> slug => erreur
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /** Message court d'une erreur de bundle : le fichier et la ligne suffisent à son auteur pour la retrouver. */
    public static function describeError(\Throwable $e): string
    {
        return sprintf('%s (%s:%d)', $e->getMessage(), basename($e->getFile()), $e->getLine());
    }

    /** Exécute une étape du bundle en notant les routes qu'il ajoute ; en cas d'erreur, le retire entièrement. */
    private function guard(string $class, callable $step): void
    {
        $router = $this->app->router();
        $before = count($router->routes());
        $error  = null;
        try {
            BundleQuarantine::track($this->slugs[$class] ?? $class, $this->versions[$class] ?? null, $step);
        } catch (\Throwable $e) {
            $error = $e;
        }
        $this->routes[$class] = array_merge($this->routes[$class] ?? [], array_slice($router->routes(), $before));

        if ($error !== null) {
            unset($this->bundles[$class]);
            $router->removeRoutes($this->routes[$class]);
            $slug = $this->slugs[$class] ?? $class;
            $this->failures[$slug] = self::describeError($error);
            Log::error('bundle_failed_not_loaded', ['slug' => $slug, 'error' => $this->failures[$slug]]);
        }
    }

    /**
     * @return Bundle[]
     */
    public function getBundles(): array
    {
        return $this->bundles;
    }

    /**
     * Un bundle est réellement actif (routes chargées, services enregistrés) s'il a
     * été à la fois découvert sur le disque ET activé via FeatureManager — voir
     * BundleServiceProvider::register(). Un slug activé par FeatureManager mais
     * absent du disque (bundle désinstallé, ou bundle pilote pas encore installé
     * depuis /admin/bundles/market) n'est PAS actif : contrairement à
     * FeatureManager::isEnabled(), qui ne reflète que le réglage stocké, ceci
     * reflète l'état réel après boot. À utiliser partout où du code suppose
     * qu'une route/vue du bundle existe réellement.
     */
    public function isActive(string $slug): bool
    {
        foreach ($this->bundles as $bundle) {
            if ($bundle->getName() === $slug) {
                return true;
            }
        }
        return false;
    }

    /**
     * Dossier d'assets statiques déclaré par le bundle actif $slug via
     * loadAssetsFrom(), ou null si le bundle est inactif ou n'a jamais
     * appelé loadAssetsFrom(). Utilisé par BundleAssetController et par
     * les helpers bundle_asset()/bundle_asset_path().
     */
    public function assetsPathFor(string $slug): ?string
    {
        foreach ($this->bundles as $bundle) {
            if ($bundle->getName() === $slug) {
                return $bundle->getAssetsPath();
            }
        }
        return null;
    }

    /** Version du bundle actif $slug (pour le cache-busting de ses assets), ou null si inactif. */
    public function versionOf(string $slug): ?string
    {
        foreach ($this->bundles as $bundle) {
            if ($bundle->getName() === $slug) {
                return $bundle->getVersion();
            }
        }
        return null;
    }
}
