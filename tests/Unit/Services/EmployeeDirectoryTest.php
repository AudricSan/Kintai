<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Auth\PermissionService;
use kintai\Core\Repositories\RoleAssignmentRepositoryInterface;
use kintai\Core\Repositories\RoleRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Services\EmployeeDirectory;
use PHPUnit\Framework\TestCase;

final class EmployeeDirectoryTest extends TestCase
{
    /** Magasin 1 : 5 et 6 (supprimé) ; magasin 2 : 5 et 7 ; 8 sans magasin. 7 est Owner. */
    private function directory(): EmployeeDirectory
    {
        $members = [1 => [5, 6], 2 => [5, 7]];

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findAll')->willReturn([
            ['id' => 5, 'deleted_at' => null],
            ['id' => 6, 'deleted_at' => '2026-10-01 10:00:00'],
            ['id' => 7, 'deleted_at' => null],
            ['id' => 8, 'deleted_at' => null],
        ]);
        $storeUsers = $this->createStub(StoreUserRepositoryInterface::class);
        $storeUsers->method('findByStore')->willReturnCallback(
            static fn(int $storeId): array => array_map(static fn(int $id): array => ['user_id' => $id], $members[$storeId] ?? [])
        );
        $storeUsers->method('findByUser')->willReturnCallback(static fn(int $userId): array => array_map(
            static fn(int $storeId): array => ['store_id' => $storeId],
            array_keys(array_filter($members, static fn(array $ids): bool => in_array($userId, $ids, true)))
        ));
        $assignments = $this->createStub(RoleAssignmentRepositoryInterface::class);
        $assignments->method('findByScope')->willReturn([['id' => 1, 'user_id' => 7, 'role_id' => 10, 'scope_type' => 'global', 'scope_id' => null]]);
        $roles = $this->createStub(RoleRepositoryInterface::class);
        $roles->method('findById')->willReturn(['id' => 10, 'is_system' => 1]);

        return new EmployeeDirectory($users, $storeUsers, new PermissionService($assignments, $roles));
    }

    public function testVisibleHidesDeletedAccountsAndOtherStores(): void
    {
        $this->assertSame([5 => 0, 7 => 1, 8 => 0], array_column($this->directory()->visible(null), 'is_admin', 'id'));
        $this->assertSame([5], array_column($this->directory()->visible([1]), 'id'));
        $this->assertSame([], $this->directory()->visible([]));
    }

    public function testStoreFilter(): void
    {
        $directory = $this->directory();
        $users     = $directory->visible(null);
        $storeIds  = $directory->storeIdsByUser($users, [1, 2]);

        $this->assertSame([5 => [1, 2], 7 => [2], 8 => []], $storeIds);
        $this->assertSame([5 => [1], 7 => [], 8 => []], $directory->storeIdsByUser($users, [1]));
        $this->assertSame([5, 7, 8], array_column(EmployeeDirectory::filterByStore($users, $storeIds, 0), 'id'));
        $this->assertSame([5, 7], array_column(EmployeeDirectory::filterByStore($users, $storeIds, 2), 'id'));
        $this->assertSame([8], array_column(EmployeeDirectory::filterByStore($users, $storeIds, -1), 'id'));
    }
}
