<?php

declare(strict_types=1);

/**
 * Installe dans cette instance un bundle en cours de développement, depuis son dossier (sans release GitHub).
 *
 *   php scripts/dev-bundle.php ../kintai-bundle-my-feature            installe ou met à jour, puis active
 *   php scripts/dev-bundle.php ../kintai-bundle-my-feature --watch    recommence à chaque fichier modifié
 *   php scripts/dev-bundle.php ../kintai-bundle-my-feature --fresh    recrée d'abord les tables du bundle (données perdues)
 *
 * Le dossier est copié dans storage/bundles/ par le vrai BundleInstallerService : manifeste vérifié, migrations jouées,
 * droits du gérant accordés à la première installation. Désinstallation : /admin/bundles/market, comme tout bundle.
 */

$folder = null;
$watch  = false;
$fresh  = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--watch') {
        $watch = true;
    } elseif ($arg === '--fresh') {
        $fresh = true;
    } elseif ($folder === null && !str_starts_with($arg, '--')) {
        $folder = $arg;
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}
if ($folder === null) {
    fwrite(STDERR, "Usage: php scripts/dev-bundle.php <bundle folder> [--watch] [--fresh]\n");
    exit(2);
}
$root = realpath($folder);
if ($root === false || !is_file($root . '/bundle.json')) {
    fwrite(STDERR, "No bundle.json in $folder\n");
    exit(1);
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
require_once BASE_PATH . '/src/Core/helpers.php';

use kintai\Core\Application;
use kintai\Core\Database\BundleMigrationRunner;
use kintai\Core\InstalledBundleAutoloader;
use kintai\Core\InstalledBundleManifestStore;
use kintai\Core\Repositories\InstalledBundleRepositoryInterface;
use kintai\Core\Services\BundleActivationService;
use kintai\Core\Services\BundleInstaller\BundleFolderPackager;
use kintai\Core\Services\BundleInstaller\BundleInstallerService;
use kintai\Core\Services\BundleInstaller\BundlePermissionGranter;
use kintai\Core\Services\UpdateService;

kintai_load_env_file(BASE_PATH);
date_default_timezone_set((require BASE_PATH . '/config/app.php')['timezone'] ?? 'UTC');

if ($watch) {
    // Chaque installation tourne dans son propre processus : une erreur fatale dans le bundle n'arrête pas la surveillance.
    $install = static function (bool $fresh) use ($root): void {
        $command = [PHP_BINARY, __FILE__, $root, ...($fresh ? ['--fresh'] : [])];
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        if (is_resource($process)) {
            proc_close($process);
        }
    };
    // Une migration jouée ne l'est qu'une fois : l'enregistrer à moitié écrite la figerait dans cet état.
    $migrations = static fn(): string => is_dir($root . '/database/migrations') ? BundleFolderPackager::fingerprint($root . '/database/migrations') : '';

    $last            = BundleFolderPackager::fingerprint($root);
    $knownMigrations = $migrations();
    $install($fresh);
    echo "Watching $root (Ctrl+C to stop)\n";
    while (true) {
        sleep(1);
        $now = BundleFolderPackager::fingerprint($root);
        if ($now === $last) {
            continue;
        }
        $last = $now;
        if ($migrations() !== $knownMigrations) {
            echo '[' . date('H:i:s') . "] Paused: database/migrations changed. When your migration is ready, stop with Ctrl+C and start again,"
                . " with --fresh if you edited a migration that had already run (it recreates this bundle's tables and deletes their data).\n";
            continue;
        }
        $install(false);
    }
}

$syntaxErrors = BundleFolderPackager::syntaxErrors($root);
if ($syntaxErrors !== []) {
    fwrite(STDERR, '[' . date('H:i:s') . "] Not installed, PHP syntax error:\n  " . implode("\n  ", $syntaxErrors) . "\n");
    exit(1);
}

$manifest = json_decode((string) file_get_contents($root . '/bundle.json'), true);
$slug     = is_string($manifest['slug'] ?? null) ? $manifest['slug'] : '';
$version  = is_string($manifest['version'] ?? null) ? $manifest['version'] : '';

// La copie déjà installée n'est pas chargée : si elle contient une erreur fatale, elle empêcherait d'installer sa propre
// correction. Elle est remise en place si l'installation échoue.
$store    = new InstalledBundleManifestStore();
$previous = $store->all()[$slug]['active_version'] ?? null;
if ($previous !== null) {
    $store->remove($slug);
}
$installed = false;
register_shutdown_function(static function () use (&$installed, $store, $slug, $previous): void {
    if (!$installed && $previous !== null) {
        $store->setActiveVersion($slug, $previous);
    }
    // Application masque les erreurs fatales hors mode debug : sans ceci, le script s'arrêterait sans rien dire.
    $error = error_get_last();
    if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
        fwrite(STDERR, '[' . date('H:i:s') . "] Fatal error: {$error['message']}\n  {$error['file']}:{$error['line']}\n");
    }
});

(new InstalledBundleAutoloader())->register();
$app = new Application(BASE_PATH);
$app->boot();
$c = $app->container();

if ($fresh && BundleInstallerService::isValidSlug($slug)) {
    $c->make(BundleMigrationRunner::class)->rollbackAll($slug, $root . '/database/migrations');
}

$installer = new BundleInstallerService(
    $c->make(UpdateService::class),
    $c->make(InstalledBundleRepositoryInterface::class),
    releaseFetcher: static fn(string $repository, string $wanted): string => 'local://' . $slug,
    zipDownloader: static function (string $url, string $destination) use ($root, $slug): bool {
        if (!is_dir(dirname($destination))) {
            mkdir(dirname($destination), 0755, true);
        }
        BundleFolderPackager::package($root, $destination, $slug);
        return true;
    },
    migrationRunner: $c->make(BundleMigrationRunner::class),
    permissionGranter: $c->make(BundlePermissionGranter::class),
);
$result = $installer->install($slug, 'https://github.com/local/kintai-bundle-' . $slug, $version);
if (!$result->activated) {
    fwrite(STDERR, '[' . date('H:i:s') . "] Not installed: {$result->error}\n");
    exit(1);
}
$installed = true;
(new InstalledBundleAutoloader())->register();

$state = $c->make(BundleActivationService::class)->activateIfRoom($slug);
echo '[' . date('H:i:s') . "] $slug $version installed" . ($state === BundleActivationService::QUOTA_FULL
    ? ", but not enabled: the plan's bundle limit is reached. Disable another bundle in /admin/bundles, or install an offline license (storage/app/license.token)."
    : ' and enabled.') . "\n";
