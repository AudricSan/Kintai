<?php

declare(strict_types=1);

/**
 * Génère le squelette d'un bundle conforme au contrat (classe, route, vue, traductions en/fr/ja, tests de conformité,
 * CI, README) à partir de scripts/bundle-template/.
 *
 *   php scripts/new-bundle.php my-feature --name="My feature" [--dir=..] [--author=github-login]
 *
 * Crée {dir}/kintai-bundle-{slug}/ (par défaut à côté de Kintai, ou dans KintaiBundleDev/ si ce dossier existe). Refuse
 * d'écraser un dossier existant. Le chemin de Kintai est noté dans .kintai-path (ignoré par Git) : les tests du bundle le
 * retrouvent où qu'il soit.
 */

use kintai\Contract\Contract;

require_once dirname(__DIR__) . '/src/Contract/Contract.php';

$options = ['name' => null, 'dir' => null, 'author' => 'your-github-login'];
$slug    = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(name|dir|author)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif ($slug === null && !str_starts_with($arg, '--')) {
        $slug = $arg;
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}

if ($slug === null || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
    fwrite(STDERR, "Usage: php scripts/new-bundle.php <slug> [--name=\"Name\"] [--dir=path] [--author=github-login]\n"
        . "The slug uses lowercase letters, digits and hyphens (e.g. daily-report).\n");
    exit(2);
}

$studly = str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
$prefix = str_replace('-', '_', $slug);
$label  = $options['name'] ?? ucwords(str_replace('-', ' ', $slug));
[$major, $minor] = array_map('intval', explode('.', Contract::VERSION));

$vars = [
    '{{slug}}'        => $slug,
    '{{Studly}}'      => $studly,
    '{{prefix}}'      => $prefix,
    '{{prefixDot}}'   => str_replace('_', '.', $prefix),
    '{{Label}}'       => addcslashes((string) $label, '"\\'),
    '{{author}}'      => (string) $options['author'],
    '{{authorLower}}' => strtolower((string) $options['author']),
    '{{contract}}'    => $major . '.' . $minor,
];

$kintai = dirname(__DIR__);
$parent = $options['dir'] ?? (is_dir(dirname($kintai) . '/KintaiBundleDev') ? dirname($kintai) . '/KintaiBundleDev' : dirname($kintai));
$target = rtrim((string) $parent, '/\\') . '/kintai-bundle-' . $slug;
if (file_exists($target)) {
    fwrite(STDERR, "The folder $target already exists: nothing was written.\n");
    exit(1);
}

$template = __DIR__ . '/bundle-template';
$map = [
    'src/Bundle.php'                    => "src/{$studly}Bundle.php",
    'src/Controllers/Web/Controller.php' => "src/Controllers/Web/{$studly}Controller.php",
    'Views/index.php'                   => 'Views/index.php',
    'gitignore'                         => '.gitignore',
    'tests/ContractTest.php'            => 'tests/ContractTest.php',
];

$written = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($template, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!str_ends_with($file->getFilename(), '.tpl')) {
        continue;
    }
    $relative = substr(str_replace('\\', '/', substr($file->getPathname(), strlen($template) + 1)), 0, -4);
    $dest     = $target . '/' . ($map[$relative] ?? $relative);
    if (basename($dest) === '.gitkeep') {
        $dest = dirname($dest) . '/.gitkeep';
    }
    if (!is_dir(dirname($dest))) {
        mkdir(dirname($dest), 0755, true);
    }
    file_put_contents($dest, strtr((string) file_get_contents($file->getPathname()), $vars));
    $written[] = substr($dest, strlen($target) + 1);
}
file_put_contents($target . '/.kintai-path', $kintai . "\n");
copy($kintai . '/LICENSE', $target . '/LICENSE');
$written[] = 'LICENSE';
sort($written);

echo "Bundle \"$slug\" created in $target (" . count($written) . " files):\n";
foreach ($written as $f) {
    echo "  $f\n";
}
echo "\nRun its tests:\n  cd \"$target\" && php \"$kintai/vendor/bin/phpunit\"\n"
    . "Try it in this Kintai:\n  php \"$kintai/scripts/dev-bundle.php\" \"$target\" --watch\n"
    . "Guide: https://github.com/AudricSan/Kintai/wiki/Creating-a-Bundle\n";
