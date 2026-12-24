<?php

declare(strict_types=1);

namespace kintai\Tests\Bundles\CoffeeFund\Controllers;

use kintai\Bundles\Installed\CoffeeFund\Controllers\Web\CoffeeFundController;
use kintai\Bundles\Installed\CoffeeFund\Repositories\ContributionRepositoryInterface;
use kintai\Contract\Auth\PermissionService;
use kintai\Contract\Data\StoreRepositoryInterface;
use kintai\Contract\Data\UserRepositoryInterface;
use kintai\Contract\Exceptions\ForbiddenException;
use kintai\Contract\Http\Request;
use kintai\Contract\Services\AuditLogger;
use kintai\Contract\View\ViewRenderer;
use PHPUnit\Framework\TestCase;

/** A manager of store 1 must never touch the money of store 2. */
final class CoffeeFundControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
    }

    public function testCannotAddMoneyToAStoreOutsideTheirScope(): void
    {
        $contributions = $this->createMock(ContributionRepositoryInterface::class);
        $contributions->expects($this->never())->method('add');

        $this->expectException(ForbiddenException::class);
        $this->controller($contributions)->store($this->request(managedStoreIds: [1], post: ['store_id' => '2', 'amount' => '5']));
    }

    public function testCannotDeleteAContributionOfAnotherStore(): void
    {
        $contributions = $this->createMock(ContributionRepositoryInterface::class);
        $contributions->method('find')->willReturn(['id' => 7, 'store_id' => 2]);
        $contributions->expects($this->never())->method('delete');

        $request = $this->request(managedStoreIds: [1]);
        $request->setRouteParams(['id' => '7']);

        $this->expectException(ForbiddenException::class);
        $this->controller($contributions)->destroy($request);
    }

    private function controller(ContributionRepositoryInterface $contributions): CoffeeFundController
    {
        return new CoffeeFundController(
            new ViewRenderer(sys_get_temp_dir()),
            $contributions,
            $this->createStub(StoreRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            (new \ReflectionClass(PermissionService::class))->newInstanceWithoutConstructor(),
            new AuditLogger(),
        );
    }

    /**
     * @param int[]|null $managedStoreIds what PermissionMiddleware would have set
     * @param array<string, string> $post
     */
    private function request(?array $managedStoreIds, array $post = []): Request
    {
        $_POST   = $post;
        $request = new Request();
        $request->setAttribute('auth_user', ['id' => 1]);
        $request->setAttribute('managed_store_ids', $managedStoreIds);

        return $request;
    }
}
