<?php

declare(strict_types=1);

namespace kintai\Core;

use kintai\Core\Services\Log;

/**
 * Met en quarantaine un bundle installé dont le chargement provoque une erreur fatale PHP. Une fatale ne se rattrape
 * pas (ni try/catch, ni Throwable) et bloquerait tout Kintai à chaque requête : la fonction d'arrêt note donc quel
 * bundle était en cours de chargement, et la découverte suivante le laisse de côté sans charger sa classe.
 *
 * Fichier storage/bundles/quarantine.json : slug => {version, error, at}. Une entrée ne vaut que pour la version
 * active au moment de la fatale : installer une autre version lève la quarantaine, sans autre geste.
 */
final class BundleQuarantine
{
    private const FATAL_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    /** Fatales dues aux ressources du serveur, pas au code du bundle : jamais de quarantaine. */
    private const RESOURCE_MESSAGES = ['Allowed memory size', 'Maximum execution time'];

    /** @var array{slug: string, version: string}|null Bundle en cours de chargement. */
    private static ?array $loading = null;

    private static bool $shutdownRegistered = false;

    private readonly string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? storage_path('bundles/quarantine.json');
    }

    /**
     * Enregistre la fonction d'arrêt, une seule fois par processus. À appeler avant le premier chargement de bundle.
     */
    public static function registerShutdownHandler(?string $path = null): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(static function () use ($path): void {
            (new self($path))->handleShutdown(error_get_last());
        });
    }

    /** Exécute $step en signalant que le bundle $slug (version $version) est en cours de chargement. */
    public static function track(string $slug, ?string $version, callable $step): mixed
    {
        if ($version === null || $version === '') {
            return $step();
        }
        $previous = self::$loading;
        self::$loading = ['slug' => $slug, 'version' => $version];
        try {
            return $step();
        } finally {
            self::$loading = $previous;
        }
    }

    /**
     * Appelée à l'arrêt du script : si la dernière erreur est fatale et qu'un bundle était en cours de chargement,
     * il est mis en quarantaine. Une fatale hors chargement (pendant une requête) ne touche à rien.
     *
     * @param array{type: int, message: string, file: string, line: int}|null $error
     */
    public function handleShutdown(?array $error): void
    {
        $loading = self::$loading;
        if ($error === null || $loading === null || !in_array($error['type'], self::FATAL_TYPES, true)) {
            return;
        }
        foreach (self::RESOURCE_MESSAGES as $resource) {
            if (str_contains($error['message'], $resource)) {
                return;
            }
        }

        $message = sprintf('%s (%s:%d)', $error['message'], basename($error['file']), $error['line']);
        try {
            $this->record($loading['slug'], $loading['version'], $message);
        } catch (\Throwable) {
            // À l'arrêt, rien à faire de plus : le bundle sera simplement retenté à la requête suivante.
        }
        try {
            Log::error('bundle_quarantined', ['slug' => $loading['slug'], 'version' => $loading['version'], 'error' => $message]);
        } catch (\Throwable) {
        }
    }

    /** Ajoute (ou remplace) l'entrée du bundle, en conservant celles des autres. */
    public function record(string $slug, string $version, string $error): void
    {
        $entries = $this->entries();
        $entries[$slug] = ['version' => $version, 'error' => $error, 'at' => date('c')];

        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        // Écriture atomique : un fichier temporaire puis rename, jamais un quarantine.json à moitié écrit.
        $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (!rename($tmp, $this->path)) {
            @unlink($tmp);
        }
    }

    /** Erreur d'origine si $slug est en quarantaine pour cette version, sinon null. */
    public function errorFor(string $slug, string $version): ?string
    {
        $entry = $this->entries()[$slug] ?? null;
        return $entry !== null && $entry['version'] === $version ? $entry['error'] : null;
    }

    /** @return array<string, array{version: string, error: string, at: string}> */
    private function entries(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($data)) {
            return [];
        }
        $entries = [];
        foreach ($data as $slug => $entry) {
            if (is_array($entry) && is_string($entry['version'] ?? null) && is_string($entry['error'] ?? null)) {
                $entries[(string) $slug] = ['version' => $entry['version'], 'error' => $entry['error'], 'at' => (string) ($entry['at'] ?? '')];
            }
        }
        return $entries;
    }
}
