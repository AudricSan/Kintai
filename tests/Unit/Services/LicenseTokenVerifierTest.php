<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Services\LicenseTokenVerifier;
use kintai\Tests\Support\TestSigningKeypair;
use PHPUnit\Framework\TestCase;

final class LicenseTokenVerifierTest extends TestCase
{
    /** @var array{private: string, public: string} */
    private static array $keypair;
    /** @var array{private: string, public: string} Paire non liee, pour tester le rejet d'une mauvaise cle. */
    private static array $otherKeypair;

    public static function setUpBeforeClass(): void
    {
        self::$keypair = TestSigningKeypair::generate();
        self::$otherKeypair = TestSigningKeypair::generate();
    }

    private function sign(array $payload): string
    {
        return TestSigningKeypair::jwt($payload, self::$keypair['private']);
    }

    public function testVerifyReturnsNullWithoutConfiguredPublicKey(): void
    {
        $verifier = new LicenseTokenVerifier(null);

        $this->assertFalse($verifier->isConfigured());
        $this->assertNull($verifier->verify($this->sign(['a' => 1])));
    }

    public function testVerifyDecodesAValidToken(): void
    {
        $verifier = new LicenseTokenVerifier(self::$keypair['public']);

        $payload = $verifier->verify($this->sign(['lic_id' => 42, 'limits' => ['max_stores' => 3]]));

        $this->assertSame(['lic_id' => 42, 'limits' => ['max_stores' => 3]], $payload);
    }

    public function testVerifyRejectsTokenSignedByADifferentKey(): void
    {
        $verifier = new LicenseTokenVerifier(self::$otherKeypair['public']);

        $this->assertNull($verifier->verify($this->sign(['lic_id' => 42])));
    }

    public function testVerifyRejectsTamperedPayload(): void
    {
        $verifier = new LicenseTokenVerifier(self::$keypair['public']);
        [$header, , $signature] = explode('.', $this->sign(['limits' => ['max_stores' => 1]]));
        $tamperedPayload = rtrim(strtr(base64_encode('{"limits":{"max_stores":9999}}'), '+/', '-_'), '=');

        $this->assertNull($verifier->verify($header . '.' . $tamperedPayload . '.' . $signature));
    }

    public function testVerifyRejectsTamperedHeader(): void
    {
        $verifier = new LicenseTokenVerifier(self::$keypair['public']);
        [, $payload, $signature] = explode('.', $this->sign(['a' => 1]));
        $header = rtrim(strtr(base64_encode('{"typ":"JWT","alg":"RS256","kid":"other"}'), '+/', '-_'), '=');

        $this->assertNull($verifier->verify($header . '.' . $payload . '.' . $signature));
    }

    public function testVerifyRejectsAlgNoneAndOtherAlgorithms(): void
    {
        $verifier = new LicenseTokenVerifier(self::$keypair['public']);

        $this->assertNull($verifier->verify(TestSigningKeypair::jwt(['a' => 1], self::$keypair['private'], 'none')));
        $this->assertNull($verifier->verify(TestSigningKeypair::jwt(['a' => 1], self::$keypair['private'], 'HS256')));
    }

    public function testVerifyRejectsTheLegacyTwoPartFormat(): void
    {
        $verifier = new LicenseTokenVerifier(self::$keypair['public']);
        [, $payload, $signature] = explode('.', $this->sign(['a' => 1]));

        $this->assertNull($verifier->verify($payload . '.' . $signature));
    }

    public function testVerifyRejectsMalformedToken(): void
    {
        $verifier = new LicenseTokenVerifier(self::$keypair['public']);

        $this->assertNull($verifier->verify('not-a-valid-token'));
        $this->assertNull($verifier->verify(''));
    }
}
