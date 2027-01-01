<?php

declare(strict_types=1);

namespace kintai\Core\Services;

use kintai\Core\Repositories\AppSettingsRepositoryInterface;

/**
 * Client du serveur de licence distant (projet séparé "License Manager", API
 * consommée via sdk/php/LicenseClient.php côté serveur — voir son README).
 * Les appels d'activation n'ont lieu qu'après saisie d'une clé de licence.
 * Le catalogue distant est interrogé uniquement si sa configuration l'active.
 */
final class LicenseClientService
{
    private const SETTING_LICENSE_KEY  = 'license_key';
    private const SETTING_INSTANCE_ID  = 'license_instance_id';
    private const SETTING_STATE        = 'license_state';
    private const SETTING_CLAIM_NONCE  = 'license_claim_nonce';

    /** @var (callable(string, array, string): ?string)|null Transport injectable pour les tests, remplace HttpFetcher. */
    private $transport;

    public function __construct(
        private readonly AppSettingsRepositoryInterface $appSettings,
        private readonly array $config,
        private readonly HttpFetcher $http = new HttpFetcher(),
        ?callable $transport = null,
        private readonly LicenseTokenVerifier $tokenVerifier = new LicenseTokenVerifier(null),
        private readonly ?string $offlineTokenPath = null,
    ) {
        $this->transport = $transport;
    }

    public function isConfigured(): bool
    {
        if (($this->config['base_url'] ?? '') === '') {
            return false;
        }

        return $this->authMode() === 'v2'
            ? trim((string) ($this->config['product_slug'] ?? '')) !== ''
            : trim((string) ($this->config['api_key'] ?? '')) !== '';
    }

    /**
     * Lit le catalogue du produit authentifié. Null signifie que le catalogue
     * n'est pas activé pour cette instance.
     *
     * @return array{tiers: list<array<string, mixed>>, error: string|null}|null
     */
    public function availableTiers(): ?array
    {
        if (!($this->config['tier_catalog_enabled'] ?? false)) {
            return null;
        }
        if (!$this->isConfigured()) {
            return ['tiers' => [], 'error' => 'server_not_configured'];
        }
        $authMode = $this->authMode();
        if ($authMode === 'legacy') {
            return ['tiers' => [], 'error' => 'catalog_requires_v2'];
        }

        $url = $this->endpointUrl('tiers');
        $headers = ['Accept: application/json'];
        if ($authMode === 'bearer') {
            $headers[] = 'Authorization: Bearer ' . $this->config['api_key'];
        }
        $response = $this->transport !== null
            ? ($this->transport)($url, $headers, '')
            : $this->http->get($url, $headers, 10);

        if ($response === null) {
            return ['tiers' => [], 'error' => 'server_unreachable'];
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || !is_array($decoded['tiers'] ?? null)) {
            return ['tiers' => [], 'error' => 'invalid_response'];
        }
        if ($authMode === 'v2' && ($decoded['product']['slug'] ?? null) !== $this->config['product_slug']) {
            return ['tiers' => [], 'error' => 'invalid_response'];
        }

        foreach ($decoded['tiers'] as $tier) {
            if (!is_array($tier)) {
                return ['tiers' => [], 'error' => 'invalid_response'];
            }
        }

        return ['tiers' => array_values($decoded['tiers']), 'error' => null];
    }

    public function licenseKey(): ?string
    {
        $key = $this->appSettings->get(self::SETTING_LICENSE_KEY);
        return $key !== null && $key !== '' ? $key : null;
    }

    /** Identifiant stable de cette instance, généré une seule fois au premier besoin. */
    public function instanceId(): string
    {
        $id = $this->appSettings->get(self::SETTING_INSTANCE_ID);
        if ($id !== null && $id !== '') {
            return $id;
        }

        $id = bin2hex(random_bytes(16));
        $this->appSettings->set(self::SETTING_INSTANCE_ID, $id);
        return $id;
    }

    /** État en cache (pour affichage sur /admin/license), ou null si aucune licence n'a jamais été activée. */
    public function state(): ?array
    {
        $raw = $this->appSettings->get(self::SETTING_STATE);
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** Le dernier contact serveur date de plus de check_interval_hours (ou aucun n'a jamais eu lieu). */
    public function isStale(): bool
    {
        $state = $this->state();
        $checkedAt = (int) ($state['checked_at'] ?? 0);
        if ($checkedAt === 0) {
            return true;
        }
        $intervalSeconds = max(1, (int) ($this->config['check_interval_hours'] ?? 120)) * 3600;
        return (time() - $checkedAt) >= $intervalSeconds;
    }

    /** Revalide auprès du serveur si le dernier contact est trop ancien — appelé au chargement de /admin/license pour ne pas dépendre uniquement du cron. No-op si aucune clé n'est enregistrée ou si l'état est encore frais. */
    public function refreshIfStale(): ?array
    {
        if ($this->licenseKey() !== null && $this->isStale()) {
            return $this->refresh();
        }

        return null;
    }

    /**
     * Lecture pure, sans réseau : le plan payant est considéré actif si le
     * dernier contact serveur a confirmé la licence, ou si l'instance est
     * encore dans la période de grâce hors-ligne suivant la dernière
     * confirmation (serveur injoignable lors des tentatives suivantes).
     * En v2, cette période est celle du jeton signé (7 jours maximum) :
     * au-delà de son exp, plan gratuit, même si le serveur est injoignable.
     */
    public function isPaidPlanActive(): bool
    {
        if ($this->offlineLicense() !== null) {
            return true;
        }

        $state = $this->state();
        if ($state === null) {
            return false;
        }

        $status = $state['status'] ?? null;

        if ($this->authMode() === 'v2' && in_array($status, ['active', 'degraded'], true)) {
            $entitlements = $this->entitlements();
            return $entitlements !== null
                && is_numeric($entitlements['exp'] ?? null)
                && (int) $entitlements['exp'] > time();
        }

        if ($status === 'active') {
            return true;
        }

        if ($status === 'degraded') {
            $lastValidAt = (int) ($state['last_valid_at'] ?? 0);
            $graceSeconds = max(0, (int) ($this->config['grace_period_days'] ?? 0)) * 86400;
            return $lastValidAt > 0 && (time() - $lastValidAt) < $graceSeconds;
        }

        return false;
    }

    /** @return list<string>|null Null signifie qu'aucune liste ne restreint les bundles. */
    public function allowedBundles(): ?array
    {
        if (!$this->isPaidPlanActive()) {
            return null;
        }

        $limits = $this->entitlements()['limits'] ?? [];
        if (!is_array($limits) || !array_key_exists('bundles', $limits)) {
            return null;
        }

        $value = $limits['bundles'];
        if ($value === '*') {
            return null;
        }
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        $bundles = array_values(array_unique(array_filter(
            array_map(static fn(mixed $slug): string => is_scalar($slug) ? trim((string) $slug) : '', $value),
            static fn(string $slug): bool => $slug !== '',
        )));

        return in_array('*', $bundles, true) ? null : $bundles;
    }

    /**
     * Licence hors ligne : jeton JWT RS256 déposé dans storage/app/license.token, émis par LicenseManager pour CETTE
     * instance. Aucun réseau. Renvoie son payload s'il est valide (signature, produit, instance, non expiré), sinon null
     * (fichier absent, illisible, invalide ou expiré : on retombe sur le plan gratuit ou la licence en ligne).
     */
    public function offlineLicense(): ?array
    {
        $path = $this->offlineTokenPath ?? storage_path('app/license.token');
        $token = is_file($path) ? @file_get_contents($path) : false;
        if ($token === false || trim($token) === '') {
            return null;
        }

        $payload = $this->tokenVerifier->verify(trim($token));
        $productSlug = (string) ($this->config['product_slug'] ?? '');
        $instanceId = $this->appSettings->get(self::SETTING_INSTANCE_ID);
        if ($payload === null
            || $productSlug === ''
            || ($payload['product'] ?? null) !== $productSlug
            || ($payload['aud'] ?? null) !== $productSlug
            || $instanceId === null
            || $instanceId === ''
            || ($payload['instance_id'] ?? null) !== $instanceId
            || !is_numeric($payload['exp'] ?? null)
            || (int) $payload['exp'] <= time()) {
            return null;
        }

        return $payload;
    }

    /** Nonce de récupération d'achat (64 hex) : créé à la demande, gardé jusqu'à la récupération de la licence. */
    public function claimNonce(): string
    {
        $nonce = $this->pendingClaimNonce();
        if ($nonce === null) {
            $nonce = bin2hex(random_bytes(32));
            $this->appSettings->set(self::SETTING_CLAIM_NONCE, $nonce);
        }

        return $nonce;
    }

    /** Le nonce existant, sans en créer un. */
    public function pendingClaimNonce(): ?string
    {
        $nonce = $this->appSettings->get(self::SETTING_CLAIM_NONCE);
        return $nonce !== null && $nonce !== '' ? $nonce : null;
    }

    public function clearClaimNonce(): void
    {
        $this->appSettings->set(self::SETTING_CLAIM_NONCE, '');
    }

    /**
     * Lien de la boutique du serveur de licence (page /buy), avec l'instance et le nonce de récupération.
     * Le serveur web est le base_url sans le suffixe /api/v2/products ; à défaut, scheme://host[:port].
     */
    public function shopUrl(?string $tierSlug = null): string
    {
        $baseUrl = rtrim((string) $this->config['base_url'], '/');
        if (preg_match('#/api/v2/products$#', $baseUrl) === 1) {
            $web = substr($baseUrl, 0, -strlen('/api/v2/products'));
        } else {
            $parts = parse_url($baseUrl);
            $web = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }

        $query = ($tierSlug !== null && $tierSlug !== '' ? ['tier' => $tierSlug] : [])
            + ['instance' => $this->instanceId(), 'claim' => $this->claimNonce()];

        return $web . '/buy/' . rawurlencode((string) ($this->config['product_slug'] ?? '')) . '?' . http_build_query($query);
    }

    /**
     * Récupère la clé d'une licence payée sur la boutique (POST /claim, v2 uniquement).
     *
     * @return array{license_key?: string, error?: string} error : claim_not_found (paiement pas encore reçu), server_unreachable…
     */
    public function claim(): array
    {
        if (!$this->isConfigured() || $this->authMode() !== 'v2') {
            return ['error' => 'server_not_configured'];
        }
        $nonce = $this->pendingClaimNonce();
        if ($nonce === null) {
            return ['error' => 'claim_not_found'];
        }

        $headers = ['Content-Type: application/json'];
        $body = json_encode(['instance_id' => $this->instanceId(), 'claim' => $nonce], JSON_THROW_ON_ERROR);
        $url = $this->endpointUrl('claim');
        $response = $this->transport !== null
            ? ($this->transport)($url, $headers, $body)
            : $this->http->post($url, $headers, $body, 10);

        $decoded = $response === null ? null : json_decode($response, true);
        if (is_array($decoded) && is_string($decoded['license_key'] ?? null) && $decoded['license_key'] !== '') {
            return ['license_key' => $decoded['license_key']];
        }

        return ['error' => is_array($decoded) && ($decoded['error'] ?? null) === 'claim_not_found' ? 'claim_not_found' : 'server_unreachable'];
    }

    /** Active une clé de licence sur cette instance (POST /activate). */
    public function activate(string $licenseKey): array
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '') {
            return ['valid' => false, 'error' => 'missing_license_key'];
        }

        $this->appSettings->set(self::SETTING_LICENSE_KEY, $licenseKey);

        if (!$this->isConfigured()) {
            $this->writeState(['status' => 'inactive', 'checked_at' => time()]);
            return ['valid' => false, 'error' => 'server_not_configured'];
        }

        $result = $this->call('activate', [
            'license_key'    => $licenseKey,
            'instance_id'    => $this->instanceId(),
            'instance_label' => (string) (env('APP_URL', '') ?: php_uname('n')),
        ]);

        $result = $this->validateResult($result);
        $this->applyResult($result);
        return $result;
    }

    /** Revalide la licence déjà activée (POST /validate) — utilisé par le cron et le bouton "Vérifier maintenant". No-op si aucune clé n'est enregistrée. */
    public function refresh(): ?array
    {
        $licenseKey = $this->licenseKey();
        // Une licence hors ligne valide prime : aucun appel réseau, rien n'est écrasé.
        if ($licenseKey === null || !$this->isConfigured() || $this->offlineLicense() !== null) {
            return null;
        }

        $result = $this->call('validate', [
            'license_key' => $licenseKey,
            'instance_id' => $this->instanceId(),
        ]);

        $result = $this->validateResult($result);
        $this->applyResult($result);
        return $result;
    }

    /** Libère le siège occupé par cette instance et efface la licence locale. */
    public function deactivate(): void
    {
        $licenseKey = $this->licenseKey();
        if ($licenseKey !== null && $this->isConfigured()) {
            $this->call('deactivate', [
                'license_key' => $licenseKey,
                'instance_id' => $this->instanceId(),
            ]);
        }

        $this->appSettings->set(self::SETTING_LICENSE_KEY, '');
        $this->appSettings->set(self::SETTING_STATE, '');
    }

    /** @return array{valid: bool, error?: string, status?: string, type?: string, expires_at?: ?string} */
    private function call(string $endpoint, array $payload): array
    {
        $authMode = $this->authMode();
        $headers = ['Content-Type: application/json'];
        if ($authMode === 'bearer') {
            $headers[] = 'Authorization: Bearer ' . $this->config['api_key'];
        } elseif ($authMode === 'legacy') {
            $payload['api_key'] = $this->config['api_key'];
        }
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $url = $this->endpointUrl($endpoint);

        $response = $this->transport !== null
            ? ($this->transport)($url, $headers, $body)
            : $this->http->post($url, $headers, $body, 10);

        $decoded = $response === null ? null : json_decode($response, true);
        // Seule une réponse explicite du serveur ({"valid": bool}) change l'état : page HTML, portail captif ou
        // erreur sans ce champ comptent comme serveur injoignable, pour ne jamais couper un plan payé par erreur.
        if (!is_array($decoded) || !is_bool($decoded['valid'] ?? null)) {
            return ['valid' => false, 'error' => 'server_unreachable'];
        }

        return $decoded;
    }

    private function endpointUrl(string $endpoint): string
    {
        $baseUrl = rtrim((string) $this->config['base_url'], '/');
        if ($this->authMode() === 'v2') {
            $baseUrl .= '/' . rawurlencode((string) $this->config['product_slug']);
        }

        return $baseUrl . '/' . $endpoint;
    }

    private function authMode(): string
    {
        $mode = $this->config['auth_mode'] ?? 'legacy';
        if (!in_array($mode, ['legacy', 'bearer', 'v2'], true)) {
            throw new \UnexpectedValueException('Le mode d’authentification du serveur de licence est invalide.');
        }

        return $mode;
    }

    /** Traduit la réponse du serveur (ou son absence) en état local persisté. */
    private function applyResult(array $result): void
    {
        $now = time();
        $previous = $this->state();

        if (($result['error'] ?? null) === 'server_unreachable') {
            // Serveur injoignable : on garde le dernier état connu, en le marquant
            // "degraded" pour activer la logique de grâce dans isPaidPlanActive().
            $this->writeState([
                'status'             => ($previous['status'] ?? null) === 'active' || ($previous['status'] ?? null) === 'degraded' ? 'degraded' : 'inactive',
                'type'               => $previous['type'] ?? null,
                'issued_at'          => $previous['issued_at'] ?? null,
                'expires_at'         => $previous['expires_at'] ?? null,
                'max_activations'    => $previous['max_activations'] ?? null,
                'active_activations' => $previous['active_activations'] ?? null,
                'license_token'      => $previous['license_token'] ?? null,
                'last_valid_at'      => $previous['last_valid_at'] ?? null,
                'checked_at'         => $now,
            ]);
            return;
        }

        $valid = (bool) ($result['valid'] ?? false);
        $this->writeState([
            'status'             => $valid ? 'active' : 'inactive',
            'type'               => $result['type'] ?? null,
            'issued_at'          => $result['issued_at'] ?? ($previous['issued_at'] ?? null),
            'expires_at'         => $result['expires_at'] ?? null,
            'max_activations'    => $result['max_activations'] ?? ($previous['max_activations'] ?? null),
            'active_activations' => $result['active_activations'] ?? ($previous['active_activations'] ?? null),
            'license_token'      => $result['license_token'] ?? ($previous['license_token'] ?? null),
            'error'              => $valid ? null : ($result['error'] ?? null),
            'last_valid_at'      => $valid ? $now : ($previous['last_valid_at'] ?? null),
            'checked_at'         => $now,
        ]);
    }

    /**
     * Entitlements verifies cryptographiquement (type/palier/limites/expiration/
     * sieges), decodes depuis le license_token signe stocke localement — jamais
     * depuis les champs plats de state(), qu'une base self-hosted editee a la
     * main pourrait avoir falsifies. Null si aucun token n'est enregistre ou si
     * sa signature ne verifie pas (cle publique absente, token corrompu ou emis
     * par une autre cle) : l'appelant doit alors retomber sur le plan gratuit.
     */
    public function entitlements(): ?array
    {
        $offline = $this->offlineLicense();
        if ($offline !== null) {
            return $offline;
        }

        $token = $this->state()['license_token'] ?? null;
        if (!is_string($token) || $token === '') {
            return null;
        }

        return $this->verifiedEntitlement($token);
    }

    private function validateResult(array $result): array
    {
        if ($this->authMode() !== 'v2' || !($result['valid'] ?? false)) {
            return $result;
        }

        $token = $result['license_token'] ?? null;
        $entitlements = is_string($token) ? $this->verifiedEntitlement($token) : null;
        if ($entitlements === null || !is_numeric($entitlements['exp'] ?? null) || (int) $entitlements['exp'] <= time()) {
            return ['valid' => false, 'error' => 'invalid_license_token'];
        }

        return $result;
    }

    private function verifiedEntitlement(string $token): ?array
    {
        $entitlements = $this->tokenVerifier->verify($token);
        if ($entitlements === null || $this->authMode() !== 'v2') {
            return $entitlements;
        }

        $instanceId = $this->appSettings->get(self::SETTING_INSTANCE_ID);
        $productSlug = (string) ($this->config['product_slug'] ?? '');
        if ($instanceId === null
            || $productSlug === ''
            || ($entitlements['product'] ?? null) !== $productSlug
            || ($entitlements['aud'] ?? null) !== $productSlug
            || ($entitlements['instance_id'] ?? null) !== $instanceId) {
            return null;
        }

        return $entitlements;
    }

    private function writeState(array $state): void
    {
        $this->appSettings->set(self::SETTING_STATE, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
