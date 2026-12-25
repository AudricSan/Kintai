<?php

declare(strict_types=1);

namespace kintai\Bundles\Installed\CoffeeFund\Repositories;

use kintai\Bundles\Installed\CoffeeFund\Models\Contribution;

final class DatabaseContributionRepository implements ContributionRepositoryInterface
{
    public function forStores(?array $storeIds): array
    {
        $query = Contribution::query()->orderByDesc('created_at')->orderByDesc('id');
        if ($storeIds !== null) {
            $query->whereIn('store_id', $storeIds);
        }

        return array_values($query->get()->toArray());
    }

    public function find(int $id): ?array
    {
        return Contribution::query()->find($id)?->toArray();
    }

    public function add(array $data): array
    {
        return Contribution::query()->create($data)->toArray();
    }

    public function delete(int $id): void
    {
        Contribution::query()->whereKey($id)->delete();
    }
}
