<?php

declare(strict_types=1);

/**
 * Loads Kintai (this bundle runs inside it) and this bundle's own classes. Kintai is searched for in:
 *  1. the KINTAI_PATH environment variable (used by the CI);
 *  2. the .kintai-path file, written by scripts/new-bundle.php and ignored by Git;
 *  3. a "Kintai" folder next to this one, or one level above.
 */
$root       = dirname(__DIR__);
$candidates = array_filter([
    getenv('KINTAI_PATH') ?: null,
    is_file($root . '/.kintai-path') ? trim((string) file_get_contents($root . '/.kintai-path')) : null,
    dirname($root) . '/Kintai',
    dirname($root, 2) . '/Kintai',
    dirname($root, 2), // this example lives inside Kintai itself
]);

$kintai = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate . '/src/Contract/Contract.php')) {
        $kintai = rtrim($candidate, '/\\');
        break;
    }
}
if ($kintai === null) {
    fwrite(STDERR, "Kintai not found. Set KINTAI_PATH to the folder of your Kintai clone.\n");
    exit(1);
}
if (!is_file($kintai . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run \"composer install\" in $kintai first.\n");
    exit(1);
}

define('KINTAI_ROOT', $kintai);

$loader = require $kintai . '/vendor/autoload.php';
$loader->addPsr4('kintai\\Bundles\\Installed\\CoffeeFund\\', $root . '/src');
$loader->addPsr4('kintai\\Tests\\Bundles\\CoffeeFund\\', $root . '/tests');
