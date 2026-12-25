<?php

declare(strict_types=1);

namespace kintai\Core\Middleware;

use Closure;
use kintai\Core\Auth\AuthService;
use kintai\Core\Container;
use kintai\Core\Exceptions\ServiceUnavailableException;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AppSettingsService;
use kintai\Core\Services\DataMaintenanceLock;

/**
 * Ferme l'application par une 503, dans deux cas.
 *
 * 1. Le verrou fichier d'une restauration ou d'une réinitialisation est posé (DataMaintenanceLock) : tout est fermé,
 *    pages, /api/, /cron/, /login et Owner compris. Il est lu en premier et sans toucher à la base, qui est alors
 *    en cours de remplacement et ne peut pas servir de source fiable. Un en-tête Retry-After accompagne la réponse.
 * 2. Le mode maintenance est activé (réglage en base) : seules les pages web sont bloquées.
 *
 * Dans le second cas, l'API (/api/*) et les endpoints cron externes (/cron/*) restent joignables
 * pour ne pas casser les intégrations pendant la fenêtre de mise à jour.
 * L'Owner garde toujours un accès complet (y compris pour se connecter via
 * /login), afin de pouvoir désactiver la maintenance ou vérifier le site.
 */
final class MaintenanceModeMiddleware implements MiddlewareInterface
{
    private const BYPASS_PREFIXES = ['/api/', '/cron/'];

    /** Délai conseillé aux clients avant de réessayer pendant une opération sur les données (secondes). */
    private const LOCK_RETRY_AFTER = 60;

    public function __construct(
        private readonly Container $container,
        private readonly ?DataMaintenanceLock $lock = null,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (($this->lock ?? new DataMaintenanceLock())->isHeld()) {
            throw new ServiceUnavailableException(__('error_503_message'), ['Retry-After' => (string) self::LOCK_RETRY_AFTER]);
        }

        $uri = $request->uri();

        foreach (self::BYPASS_PREFIXES as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return $next($request);
            }
        }

        try {
            $settings = $this->container->make(AppSettingsService::class);
        } catch (\Throwable) {
            // Table absente (avant migration) ou DB indisponible : ne jamais bloquer le site.
            return $next($request);
        }

        if (!$settings->maintenanceModeEnabled()) {
            return $next($request);
        }

        /** @var AuthService $auth */
        $auth = $this->container->make(AuthService::class);
        if ($auth->isAdmin()) {
            return $next($request);
        }

        if ($uri === '/login') {
            return $next($request);
        }

        $message = $settings->maintenanceMessage();
        throw new ServiceUnavailableException($message !== '' ? $message : __('error_503_message'));
    }
}
