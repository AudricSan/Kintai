<?php

declare(strict_types=1);

/**
 * Amorçage minimal pour BundleQuarantineProcessTest : découverte, enregistrement et démarrage des bundles installés
 * du dossier $argv[1], dans un vrai processus (une fatale PHP ne se teste pas autrement). Affiche en JSON ce qui a
 * été découvert, et si la classe d'entrée a été chargée.
 */

use kintai\Core\Application;
use kintai\Core\BundleDiscoveryService;
use kintai\Core\BundleManager;
use kintai\Core\BundleQuarantine;
use kintai\Core\Container;
use kintai\Core\InstalledBundleManifestStore;
use kintai\Core\Router;
use kintai\Core\Services\TranslationService;
use kintai\Core\Repositories\JsonLanguageRepository;
use kintai\Core\Repositories\JsonTranslationRepository;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
if (!defined('BASE_PATH')) {
    define('BASE_PATH', $root);
}
if (!function_exists('storage_path')) {
    require $root . '/src/Core/helpers.php';
}

// Traductions : la raison de quarantaine affichée par /admin/bundles passe par __().
$translations = new TranslationService(
    new JsonTranslationRepository(BASE_PATH . '/lang', BASE_PATH . '/src/Bundles'),
    new JsonLanguageRepository(BASE_PATH . '/lang'),
);
$translations->setLocale('en');
Container::getInstance()->instance(TranslationService::class, $translations);

$dir   = $argv[1];
$store = new InstalledBundleManifestStore($dir . '/installed.json');
$entry = 'Quar\\Mod\\ModBundle';

// Autoloader « require » : le fichier de la classe d'entrée, dans la version active.
spl_autoload_register(static function (string $class) use ($dir, $store, $entry): void {
    $version = $store->all()['quar-mod']['active_version'] ?? null;
    if ($class === $entry && $version !== null) {
        require $dir . '/quar-mod/' . $version . '/src/ModBundle.php';
    }
});

BundleQuarantine::registerShutdownHandler($dir . '/quarantine.json');

$found = (new BundleDiscoveryService($dir . '/none', $store, $dir, '1.0.0'))->discover();

$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Application::class, 'router'))->setValue($app, new Router());
$manager = new BundleManager($app);
foreach ($found as $slug => $meta) {
    if (($meta['incompatible'] ?? null) === null && ($meta['load_error'] ?? null) === null) {
        $manager->registerBundle($meta['class'], $slug, ($meta['installed'] ?? false) ? $meta['version'] : null);
    }
}
$manager->boot();

echo json_encode([
    'found'  => $found,
    'loaded' => class_exists($entry, false),
    'active' => $manager->isActive('quar-mod'),
]);
