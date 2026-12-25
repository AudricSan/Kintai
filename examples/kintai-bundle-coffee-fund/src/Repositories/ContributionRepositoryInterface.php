<?php

declare(strict_types=1);

namespace kintai\Bundles\Installed\CoffeeFund\Repositories;

interface ContributionRepositoryInterface
{
    /**
     * @param int[]|null $storeIds null = every store, [] = no store at all
     * @return list<array<string, mixed>> newest first
     */
    public function forStores(?array $storeIds): array;

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;

    /**
     * @param array{store_id: int, user_id: int, amount: float, note: ?string, created_at: string} $data
     * @return array<string, mixed> the saved row, with its id
     */
    public function add(array $data): array;

    public function delete(int $id): void;
}
