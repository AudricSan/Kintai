<?php

declare(strict_types=1);

namespace kintai\Core\Services;

/**
 * Verifie localement le `license_token` signe renvoye par le serveur de
 * licence (voir config/license_server.php pour le pourquoi). RSA-SHA256 via
 * l'extension openssl : Ed25519 (openssl_sign() avec algo "0") echoue
 * silencieusement sur certains environnements (repere sur les runners Ubuntu
 * de GitHub Actions — le chargement de la cle reussit, seule la signature
 * echoue), alors que RSA+SHA256 est la combinaison la plus universellement
 * supportee. C'est cette verification, pas la simple presence d'un champ en
 * base, qui fait foi pour PlanLimitService : sans cle publique configuree ou
 * avec une signature invalide, verify() renvoie null et l'appelant retombe
 * sur le plan gratuit.
 */
final class LicenseTokenVerifier
{
    public function __construct(private readonly ?string $publicKeyPem) {}

    public function isConfigured(): bool
    {
        return $this->publicKeyPem !== null;
    }

    /** @return array|null Le payload decode si la signature est valide, sinon null. */
    public function verify(string $token): ?array
    {
        if ($this->publicKeyPem === null) {
            return null;
        }

        // JWT standard (firebase/php-jwt côté LicenseManager) : header.payload.signature, signature RS256 sur "header.payload".
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $headerJson = self::base64UrlDecode($encodedHeader);
        $header = $headerJson === false ? null : json_decode($headerJson, true);
        // Seul RS256 est accepté : jamais "none" ni un algorithme choisi par le jeton lui-même.
        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            return null;
        }

        $signature = self::base64UrlDecode($encodedSignature);
        if ($signature === false) {
            return null;
        }

        $publicKey = openssl_pkey_get_public($this->publicKeyPem);
        if ($publicKey === false) {
            return null;
        }

        if (openssl_verify($encodedHeader . '.' . $encodedPayload, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        $payloadJson = self::base64UrlDecode($encodedPayload);
        if ($payloadJson === false) {
            return null;
        }

        $payload = json_decode($payloadJson, true);
        return is_array($payload) ? $payload : null;
    }

    private static function base64UrlDecode(string $data): string|false
    {
        $padded = str_pad($data, strlen($data) + (4 - strlen($data) % 4) % 4, '=');
        return base64_decode(strtr($padded, '-_', '+/'), true);
    }
}
