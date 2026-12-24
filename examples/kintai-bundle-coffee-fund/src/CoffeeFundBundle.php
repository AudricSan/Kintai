<?php

declare(strict_types=1);

namespace kintai\Bundles\Installed\CoffeeFund;

use kintai\Bundles\Installed\CoffeeFund\Repositories\ContributionRepositoryInterface;
use kintai\Bundles\Installed\CoffeeFund\Repositories\DatabaseContributionRepository;
use kintai\Contract\Bundle;
use kintai\Contract\Extension\NavItem;

final class CoffeeFundBundle extends Bundle
{
    public function getName(): string
    {
        return 'coffee-fund';
    }

    public function getVersion(): string
    {
        return '0.1.0';
    }

    public function getLabel(): string
    {
        return __('bundle_coffee_fund');
    }

    public function getDescription(): string
    {
        return __('bundle_coffee_fund_desc');
    }

    public function register(): void
    {
        $this->app->container()->singleton(ContributionRepositoryInterface::class, fn() => new DatabaseContributionRepository());
        $this->loadViewsFrom($this->getPath() . '/Views', 'coffee-fund');
        $this->loadRoutesFrom($this->getPath() . '/routes.php');
        $this->loadAssetsFrom('public');
    }

    /** Menu entry. The label is one of the bundle's translation keys. */
    public function navigation(): array
    {
        return [
            new NavItem('coffee_fund', NavItem::MAIN, 'coffee_fund', 'coffee.fund.index', 'coffee.fund.index', 'clipboard', activePaths: ['/coffee-fund']),
        ];
    }

    /** Declares "coffee_fund.view" and "coffee_fund.manage", used in routes.php and listed on the Roles page. */
    public function permissions(): array
    {
        return ['coffee_fund' => ['view', 'manage']];
    }
}
