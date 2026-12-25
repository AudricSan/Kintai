<?php

declare(strict_types=1);

namespace kintai\Core\Services;

/**
 * Verrou fichier posé pendant une opération qui remplace ou vide les données (restauration, réinitialisation).
 *
 * Il vit dans storage/, hors de la base : il reste fiable quand la base est en cours de remplacement (table absente
 * ou réglages de la sauvegarde). MaintenanceModeMiddleware et scripts/cron.php le lisent pour fermer l'application
 * à tout le monde (API, cron et Owner compris) tant qu'il est posé.
 *
 * Un verrou plus vieux que STALE_AFTER est périmé (processus mort : erreur fatale, arrêt brutal) et ignoré.
 */
final class DataMaintenanceLock
{
    /** Durée au bout de laquelle un verrou oublié est considéré comme périmé (secondes). */
    public const STALE_AFTER = 7200;

    /** @param string|null $path Chemin du fichier ; storage/data-maintenance.lock par défaut (isolable en test via KINTAI_STORAGE_PATH). */
    public function __construct(private readonly ?string $path = null) {}

    /**
     * Pose le verrou. Refuse si un verrou valide existe déjà (autre opération en cours).
     *
     * @throws \RuntimeException Opération déjà en cours, ou fichier impossible à écrire.
     */
    public function acquire(string $reason): void
    {
        $path = $this->path();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        // Un verrou périmé est retiré, puis la création exclusive ('x') garantit qu'un seul processus le pose.
        if (file_exists($path) && !$this->isHeld()) {
            @unlink($path);
        }

        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new \RuntimeException(
                file_exists($path)
                    ? 'Une restauration ou une réinitialisation est déjà en cours.'
                    : 'Impossible de poser le verrou de maintenance : ' . $path
            );
        }

        $payload = json_encode(['acquired_at' => time(), 'reason' => $reason, 'pid' => getmypid()], JSON_UNESCAPED_UNICODE);
        fwrite($handle, (string) $payload);
        fclose($handle);
    }

    public function release(): void
    {
        $path = $this->path();
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /** Vrai si un verrou non périmé est posé. */
    public function isHeld(): bool
    {
        $path = $this->path();
        // clearstatcache : le verrou est posé et levé par d'autres processus.
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return false;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $since = is_array($data) && isset($data['acquired_at']) && is_int($data['acquired_at'])
            ? $data['acquired_at']
            : (int) @filemtime($path); // contenu illisible (écriture en cours) : l'heure du fichier

        return time() - $since < self::STALE_AFTER;
    }

    private function path(): string
    {
        return $this->path ?? storage_path('data-maintenance.lock');
    }
}
