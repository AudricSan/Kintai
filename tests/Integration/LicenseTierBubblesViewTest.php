<?php

declare(strict_types=1);

namespace kintai\Tests\Integration;

use kintai\Core\Container;
use kintai\Core\Router;
use kintai\UI\ViewRenderer;
use PHPUnit\Framework\TestCase;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__, 2));
}

/** Catalogue de licence : une bulle par offre, lien vers la boutique seulement si l'offre est achetable. */
final class LicenseTierBubblesViewTest extends TestCase
{
    private function render(bool $hasClaim, bool $paid = false): string
    {
        $router = new Router();
        foreach (['admin.license.activate', 'admin.license.refresh', 'admin.license.deactivate', 'admin.license.claim', 'admin.license', 'admin.owner_settings', 'admin.stores', 'admin.mail_test', 'admin.notifications_settings', 'admin.backup', 'admin.bundles.market', 'admin.setup', 'admin.bundles', 'admin.calendar_settings', 'admin.languages', 'admin.roles', 'admin.update'] as $i => $name) {
            $router->post('/r' . $i, [\stdClass::class, 'x'], name: $name);
        }
        Container::getInstance()->instance(Router::class, $router);

        return (new ViewRenderer(BASE_PATH . '/src/UI/View'))->renderPartial('system.license', [
            'BASE_URL' => '', 'title' => 'License', 'configured' => true, 'licenseKey' => null, 'instanceId' => 'inst-1',
            'state' => null, 'offline' => null, 'entitlements' => $paid ? ['plan_tier' => 'pro'] : null, 'isPaidActive' => $paid,
            'maxStores' => 1, 'currentStores' => 0, 'maxEmployees' => 5, 'currentEmployees' => 0, 'maxBundles' => 1, 'currentBundles' => 0,
            'shopUrl' => fn(?string $t): string => 'https://shop.test/buy/kintai?' . http_build_query(['tier' => $t, 'instance' => 'inst-1', 'claim' => str_repeat('b', 64)]),
            'hasClaim' => fn(): bool => $hasClaim,
            'tierCatalog' => ['error' => null, 'tiers' => [
                ['slug' => 'free', 'name' => 'Free', 'purchasable' => false, 'formatted_price' => null, 'limits' => ['max_stores' => 1]],
                ['slug' => 'pro', 'name' => 'Pro', 'purchasable' => true, 'formatted_price' => '9 €', 'limits' => ['max_stores' => 5, 'max_employees' => null, 'bundles' => ['*'], 'extra' => 1]],
            ]],
        ]);
    }

    public function testPurchasableTierLinksToTheShopAndFreeTierHasNoLink(): void
    {
        $html = $this->render(false);

        $this->assertSame(1, substr_count($html, 'target="_blank" rel="noopener"'));
        $this->assertStringContainsString('tier=pro&amp;instance=inst-1&amp;claim=' . str_repeat('b', 64), $html);
        $this->assertStringNotContainsString('tier=free', $html);
        $this->assertStringContainsString('<div class="tier-bubble"', $html);
        $this->assertStringNotContainsString('Extra : 1', $html, 'au plus 3 limites par bulle');
        $this->assertStringNotContainsString('admin.license.claim', $html);
    }

    public function testClaimFormShownOnlyWhenNonceExistsAndPlanNotPaid(): void
    {
        $this->assertStringContainsString('class="tier-claim"', $this->render(true));
        $this->assertStringNotContainsString('class="tier-claim"', $this->render(false));
        $this->assertStringNotContainsString('class="tier-claim"', $this->render(true, true));
    }

    public function testCurrentTierIsHighlighted(): void
    {
        $this->assertSame(1, substr_count($this->render(false, true), 'tier-bubble--current'));
    }
}
