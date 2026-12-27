<?php

/**
 * Configuration du client de licence distant (déblocage du plan payant).
 *
 * Le plan gratuit (voir PlanLimitService) fonctionne intégralement sans réseau —
 * cette config ne sert que si l'Owner saisit une clé de licence sur /admin/license.
 * `base_url`/`product_slug` identifient le produit "kintai" dans l'API v2 du
 * serveur de licence. Cette API publique n'utilise pas de clé produit partagée.
 * La clé `license_key` (par instance, saisie par l'Owner) est stockée en base,
 * pas ici — voir LicenseClientService.
 * `auth_mode=legacy` conserve le protocole historique ; `v2` utilise l'API actuelle.
 *
 * Par défaut, le serveur officiel : une installation neuve peut activer une
 * licence sans rien configurer. Pour un serveur privé, les valeurs peuvent
 * être remplacées dans .env :
 *
 *   LICENSE_SERVER_URL=https://exemple.com/api/v2/products
 *   LICENSE_SERVER_PRODUCT_SLUG=kintai
 *   LICENSE_SERVER_AUTH_MODE=v2
 *   LICENSE_SERVER_PUBLIC_KEY_B64=... (cle RSA publique, voir ci-dessous)
 *
 * Une variable vide (comme dans .env.example) garde la valeur officielle.
 * L'ancienne clé API n'est requise que pour les modes `legacy` et `bearer`.
 * Aucun appel d'activation n'est fait tant qu'aucune clé de licence n'est saisie.
 *
 * `public_key_pem` verifie le license_token signe renvoye par activate/validate
 * (voir LicenseTokenVerifier) : c'est ce jeton, pas les champs plats de la
 * reponse, qui fait foi pour les limites (stores/employes/bundles) une fois
 * decode — un client self-hosted qui editerait sa base locale ne peut pas se
 * fabriquer un token valide sans la cle PRIVEE, qui ne quitte jamais le
 * serveur de licence. Valeur fournie par l'operateur du serveur de licence
 * (cote License Manager : scripts/generate-signing-key.php), a copier telle
 * quelle en base64 dans LICENSE_SERVER_PUBLIC_KEY_B64.
 */

declare(strict_types=1);

// Serveur officiel ; l'API v2 n'utilise pas de clé produit partagée.
$official = [
    'url'            => 'https://licence.audricrosier.be/api/v2/products',
    'product_slug'   => 'kintai',
    'api_key'        => '',
    'public_key_b64' => 'LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0NCk1JSUJJakFOQmdrcWhraUc5dzBCQVFFRkFBT0NBUThBTUlJQkNnS0NBUUVBcC9NY00wV0d2SERiTWVnS2FUZUcNCjJsMHJJOC9KSStGcGtVQlQ2VE55V0NTUjFPQk1GMTZoODBrRW1ReXgzTWwwVGJNcTJCb215ZmpCdDhDMVV4ZWQNCmlCSGVQVUpQN2o0N1dYb3htV1BzVE1DRXRsM2FqRVB3ME5NYmdLTnpmUzhnUW5nZ0RIaUpScEdicHVXWVhXVGwNCmxBRThuRVZvcnZ1eFFiWnZhT1gzZEgzNXVTN1p4SGdlY21vM1YwZmZsTG84eVBrRHlGbnZ1ejRxY3lDR3laOGoNCm84NDM5UU5vS0oxU3RNN3JOR1NVNjdqK0dpSHN5QzY1akNyUUdJNi9pQlo0ME1haFE3TDQwL3A0UjBSdTRwMkcNCjhJbnRTenpocUFxWTVhZXJmK0VxWkJSanhLMnNCd25IcURBWnMxWXVKNkNmQ1lOTGJlNEtQSXlqb1d6dkFNZTYNCmdRSURBUUFCDQotLS0tLUVORCBQVUJMSUMgS0VZLS0tLS0NCg==',
];
// Valeur de .env si elle est renseignée, sinon la valeur officielle.
$envOr = static fn(string $key, string $default): string => ($value = trim((string) env($key, ''))) !== '' ? $value : $default;

$baseUrl = rtrim($envOr('LICENSE_SERVER_URL', $official['url']), '/');
$authMode = strtolower($envOr('LICENSE_SERVER_AUTH_MODE', 'v2'));
// Un ancien .env peut encore contenir "legacy" : le serveur officiel est maintenant en API v2.
if ($baseUrl === $official['url']) {
    $authMode = 'v2';
}

$publicKeyB64 = $envOr('LICENSE_SERVER_PUBLIC_KEY_B64', $official['public_key_b64']);
if (!in_array($authMode, ['legacy', 'bearer', 'v2'], true)) {
    throw new UnexpectedValueException('LICENSE_SERVER_AUTH_MODE doit valoir legacy, bearer ou v2.');
}

$config = [
    'base_url'             => $baseUrl,
    'product_slug'         => $envOr('LICENSE_SERVER_PRODUCT_SLUG', $official['product_slug']),
    'api_key'              => $envOr('LICENSE_SERVER_API_KEY', $official['api_key']),
    'auth_mode'            => $authMode,
    'tier_catalog_enabled' => filter_var(env('LICENSE_SERVER_TIER_CATALOG_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    // LICENSE_BYPASS=true : lève toutes les limites du plan gratuit sans clé de licence (développement, démonstration).
    'bypass'               => filter_var(env('LICENSE_BYPASS', false), FILTER_VALIDATE_BOOLEAN),
    'check_interval_hours' => (int) env('LICENSE_SERVER_CHECK_INTERVAL_HOURS', 24),
    'grace_period_days'    => (int) env('LICENSE_SERVER_GRACE_PERIOD_DAYS', 14),
    'public_key_pem'       => $publicKeyB64 !== '' ? (base64_decode($publicKeyB64, true) ?: null) : null,
];

// Remplacement ignoré par Git, réservé au serveur web local pour ne jamais toucher au .env existant.
$localConfigPath = dirname(__DIR__) . '/storage/license_server.local.php';
if (PHP_SAPI !== 'cli' && is_file($localConfigPath)) {
    $localConfig = require $localConfigPath;
    if (!is_array($localConfig)) {
        throw new UnexpectedValueException('storage/license_server.local.php doit retourner un tableau.');
    }
    $config = array_replace($config, $localConfig);
}

if (!in_array($config['auth_mode'] ?? null, ['legacy', 'bearer', 'v2'], true)) {
    throw new UnexpectedValueException('Le mode d’authentification du serveur de licence est invalide.');
}

return $config;
