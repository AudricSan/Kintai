<?php

declare(strict_types=1);

namespace kintai\Core\Services\BundleInstaller;

/**
 * Met un dossier de bundle en développement au format d'une archive de release GitHub (un seul dossier racine), pour
 * que scripts/dev-bundle.php passe par le vrai BundleInstallerService : même vérification du manifeste, mêmes
 * migrations, mêmes droits qu'une installation depuis le catalogue.
 */
final class BundleFolderPackager
{
    /** Dossiers de développement, inutiles à l'exécution. */
    private const EXCLUDED_DIRS = ['.git', '.github', '.idea', '.vscode', 'vendor', 'node_modules', 'tests'];

    /** @return array<string, string> chemin relatif (séparateur « / ») => chemin absolu, trié */
    public static function files(string $folder): array
    {
        $folder = rtrim(str_replace('\\', '/', $folder), '/');
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), self::EXCLUDED_DIRS, true),
        );

        $files = [];
        foreach (new \RecursiveIteratorIterator($filter) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $files[substr($path, strlen($folder) + 1)] = $path;
        }
        ksort($files);

        return $files;
    }

    /** Empreinte qui change dès qu'un fichier est ajouté, retiré ou modifié (mode --watch). */
    public static function fingerprint(string $folder): string
    {
        clearstatcache();
        $state = '';
        foreach (self::files($folder) as $relative => $path) {
            $state .= $relative . '|' . @filemtime($path) . '|' . @filesize($path) . "\n";
        }

        return hash('sha256', $state);
    }

    /** @return list<string> erreurs de syntaxe PHP, « fichier:ligne: message » */
    public static function syntaxErrors(string $folder): array
    {
        $errors = [];
        foreach (self::files($folder) as $relative => $path) {
            if (!str_ends_with($relative, '.php')) {
                continue;
            }
            try {
                token_get_all((string) file_get_contents($path), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $errors[] = "{$relative}:{$e->getLine()}: {$e->getMessage()}";
            }
        }

        return $errors;
    }

    /** @throws \RuntimeException si l'archive ne peut pas être écrite */
    public static function package(string $folder, string $zipPath, string $slug): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Cannot create $zipPath.");
        }
        foreach (self::files($folder) as $relative => $path) {
            $zip->addFile($path, "kintai-bundle-{$slug}/{$relative}");
        }
        if (!$zip->close()) {
            throw new \RuntimeException("Cannot write $zipPath.");
        }
    }
}
