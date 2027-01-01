<?php

declare(strict_types=1);

namespace kintai\Core\Cron;

use kintai\Core\Repositories\DatabaseAppSettingsRepository;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AppSettingsService;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\BackupService;
use kintai\Core\Services\SystemNotificationService;

/**
 * Sert la dernière sauvegarde (`backup_*.zip`) à un script externe (scripts/fetch-backup.ps1) : copie hors serveur par
 * récupération, sans aucun secret de stockage tiers sur le serveur. Réservée aux jetons créés pour cette tâche
 * (CronRunner::TOKEN_BOUND_JOBS).
 */
final class BackupDownloadJob implements CronJobInterface
{
    private readonly AppSettingsService $settings;
    private readonly BackupService $backupService;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        ?AppSettingsService $settings = null,
        ?BackupService $backupService = null,
    ) {
        // Pas de « ??= » sur une propriété promue en lecture seule : elle lèverait une Error si l'argument est null.
        $this->settings      = $settings ?? new AppSettingsService(new DatabaseAppSettingsRepository());
        $this->backupService = $backupService ?? new BackupService();
    }

    public function getName(): string
    {
        return 'backup-download';
    }

    public function run(Request $request): Response
    {
        $path = $this->backupService->latest();
        if ($path === null) {
            return Response::json(['ok' => false, 'error' => 'Aucune sauvegarde disponible.'], 404);
        }

        $filename = basename($path);
        $etag     = '"' . $filename . '-' . filesize($path) . '"';

        if ($this->matches($request->header('If-None-Match'), $etag)) {
            // La copie distante est déjà à jour : c'est la preuve qu'attend l'alerte « copie hors serveur trop ancienne ».
            $this->markFetched();
            return Response::empty(304)->withHeader('ETag', $etag)->withHeader('Cache-Control', 'no-store');
        }

        set_time_limit(0);
        $size = filesize($path);

        // Date et journal seulement une fois le fichier parti en entier : un téléchargement coupé chaque jour (limite
        // de temps du mutualisé) doit laisser l'alerte « copie hors serveur trop ancienne » se déclencher.
        return Response::fileStream($path, 'application/zip', $filename)
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Kintai-Backup', $filename)
            ->afterSend(function () use ($request, $filename, $size): void {
                $this->markFetched();
                $this->auditLogger->log($request, 'backup.downloaded', 'system', null, [
                    'filename' => $filename,
                    'size'     => $size,
                    'source'   => 'cron',
                ]);
            });
    }

    /** « If-None-Match » peut lister plusieurs ETag séparés par des virgules ; « * » vaut pour tout. */
    private function matches(?string $header, string $etag): bool
    {
        if ($header === null) {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag) {
                return true;
            }
        }
        return false;
    }

    private function markFetched(): void
    {
        $this->settings->setMany([SystemNotificationService::BACKUP_FETCHED_KEY => date('Y-m-d H:i:s')]);
    }
}
