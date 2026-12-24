<?php

declare(strict_types=1);

namespace kintai\Tests\Bundles\CoffeeFund\Repositories;

use Illuminate\Database\Capsule\Manager as Capsule;
use kintai\Bundles\Installed\CoffeeFund\Repositories\DatabaseContributionRepository;
use PHPUnit\Framework\TestCase;

/** Runs the real migration on an in-memory SQLite database. */
final class DatabaseContributionRepositoryTest extends TestCase
{
    /** Read by the migration file, which starts with "new class($this->capsule)". */
    private Capsule $capsule;
    private DatabaseContributionRepository $contributions;

    protected function setUp(): void
    {
        $this->capsule = new Capsule();
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        (require dirname(__DIR__, 2) . '/database/migrations/2026_12_24_000001_create_coffee_fund_contributions_table.php')->up();
        $this->contributions = new DatabaseContributionRepository();
    }

    public function testNullMeansEveryStoreAndAnEmptyListMeansNone(): void
    {
        $this->add(storeId: 1);
        $this->add(storeId: 2);

        $this->assertCount(2, $this->contributions->forStores(null));
        $this->assertCount(1, $this->contributions->forStores([2]));
        $this->assertSame([], $this->contributions->forStores([]));
    }

    public function testDelete(): void
    {
        $id = $this->add(storeId: 1);
        $this->contributions->delete($id);

        $this->assertNull($this->contributions->find($id));
    }

    private function add(int $storeId): int
    {
        $row = $this->contributions->add(['store_id' => $storeId, 'user_id' => 1, 'amount' => 5.0, 'note' => null, 'created_at' => '2026-12-24 09:00:00']);

        return (int) $row['id'];
    }
}
