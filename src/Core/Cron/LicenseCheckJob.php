<?php

declare(strict_types=1);

namespace kintai\Core\Cron;

use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\LicenseClientService;

/** Revalide la licence active auprès du serveur distant une fois l'intervalle de contrôle écoulé (5 jours par défaut), quelle que soit la fréquence du cron — no-op si aucune clé n'est enregistrée (voir LicenseClientService). */
final class LicenseCheckJob implements CronJobInterface
{
    public function __construct(
        private readonly LicenseClientService $license,
    ) {}

    public function getName(): string
    {
        return 'license-check';
    }

    public function run(Request $request): Response
    {
        $result = $this->license->refreshIfStale();

        return Response::json([
            'ok'      => true,
            'checked' => $result !== null,
            'valid'   => (bool) ($result['valid'] ?? false),
        ]);
    }
}
