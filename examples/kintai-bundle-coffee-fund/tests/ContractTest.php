<?php

declare(strict_types=1);

namespace kintai\Tests\Bundles\CoffeeFund;

use kintai\Bundles\Installed\CoffeeFund\CoffeeFundBundle;
use kintai\Core\BundleContract\BundleManifest;
use kintai\Tests\Support\ContractUsageScanner;
use kintai\Tests\Support\RouteProtectionChecker;
use kintai\Tests\Support\TranslationContractChecker;
use PHPUnit\Framework\TestCase;

/** The rules every bundle follows, official or not. Keep this file as is: add your own tests next to it. */
final class ContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
    }

    public function testManifestFollowsTheSchema(): void
    {
        $this->assertSame([], BundleManifest::validationErrors($this->manifest(), 'coffee-fund'));
    }

    public function testEntryClassAgreesWithTheManifest(): void
    {
        $bundle = (new \ReflectionClass(CoffeeFundBundle::class))->newInstanceWithoutConstructor();

        $this->assertSame($this->manifest()['slug'], $bundle->getName());
        $this->assertSame($this->manifest()['version'], $bundle->getVersion());
    }

    public function testOnlyTheContractClassesAreUsed(): void
    {
        $this->assertSame([], ContractUsageScanner::violations($this->paths()));
    }

    public function testOnlyTheContractFunctionsAreCalled(): void
    {
        $this->assertSame([], ContractUsageScanner::functionViolations($this->paths()));
    }

    public function testEveryRouteIsProtected(): void
    {
        $this->assertSame([], RouteProtectionChecker::violations($this->root . '/routes.php'));
    }

    public function testTranslationsFollowTheContract(): void
    {
        $report = TranslationContractChecker::violations($this->root, 'coffee-fund', KINTAI_ROOT . '/lang');

        $this->assertSame([], array_filter($report), (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents($this->root . '/bundle.json'), true);
    }

    /** @return list<string> */
    private function paths(): array
    {
        return [$this->root . '/src', $this->root . '/Views', $this->root . '/routes.php', $this->root . '/database'];
    }
}
