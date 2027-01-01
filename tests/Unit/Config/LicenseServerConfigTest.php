<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Config;

use PHPUnit\Framework\TestCase;

/** config/license_server.php : serveur officiel par défaut, chaque valeur remplaçable dans .env. */
final class LicenseServerConfigTest extends TestCase
{
    private const KEYS = [
        'LICENSE_SERVER_URL',
        'LICENSE_SERVER_PRODUCT_SLUG',
        'LICENSE_SERVER_API_KEY',
        'LICENSE_SERVER_PUBLIC_KEY_B64', // ignorée : la clé publique est figée
        'LICENSE_SERVER_AUTH_MODE',
        'LICENSE_SERVER_TIER_CATALOG_ENABLED',
    ];

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $this->saved[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
    }

    private function config(): array
    {
        return require dirname(__DIR__, 3) . '/config/license_server.php';
    }

    public function testAnEmptyEnvironmentUsesTheOfficialServer(): void
    {
        $_ENV['LICENSE_SERVER_URL'] = ''; // comme .env.example : vide = valeur officielle
        $config = $this->config();

        $this->assertSame('https://licence.audricrosier.be/api/v2/products', $config['base_url']);
        $this->assertSame('kintai', $config['product_slug']);
        $this->assertSame('', $config['api_key']);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', (string) $config['public_key_pem']);
        $this->assertSame('v2', $config['auth_mode']);
        $this->assertTrue($config['tier_catalog_enabled']);
    }

    public function testEachValueCanBeOverriddenInTheEnvironment(): void
    {
        $_ENV['LICENSE_SERVER_URL'] = 'https://licences.example.test/api/v2/products/';
        $_ENV['LICENSE_SERVER_API_KEY'] = 'lm_private';
        $_ENV['LICENSE_SERVER_PRODUCT_SLUG'] = 'kintai-test';
        $_ENV['LICENSE_SERVER_AUTH_MODE'] = 'v2';
        $_ENV['LICENSE_SERVER_TIER_CATALOG_ENABLED'] = 'true';
        $config = $this->config();

        $this->assertSame('https://licences.example.test/api/v2/products', $config['base_url']);
        $this->assertSame('kintai-test', $config['product_slug']);
        $this->assertSame('lm_private', $config['api_key']);
        $this->assertSame('v2', $config['auth_mode']);
        $this->assertTrue($config['tier_catalog_enabled']);
    }

    public function testThePublicKeyCannotBeReplacedThroughTheEnvironment(): void
    {
        $official = $this->config()['public_key_pem'];
        $_ENV['LICENSE_SERVER_PUBLIC_KEY_B64'] = base64_encode('-----BEGIN PUBLIC KEY-----autre-----END PUBLIC KEY-----');

        $this->assertStringContainsString('BEGIN PUBLIC KEY', (string) $official);
        $this->assertSame($official, $this->config()['public_key_pem']);
    }

    public function testTheConfigHasNoBypassSwitch(): void
    {
        $this->assertArrayNotHasKey('bypass', $this->config());
    }

    public function testOldLegacySettingCannotBreakTheOfficialV2Endpoint(): void
    {
        $_ENV['LICENSE_SERVER_URL'] = '';
        $_ENV['LICENSE_SERVER_AUTH_MODE'] = 'legacy';
        $_ENV['LICENSE_SERVER_API_KEY'] = 'obsolete-key';

        $config = $this->config();

        $this->assertSame('v2', $config['auth_mode']);
        $this->assertSame('kintai', $config['product_slug']);
    }
}
