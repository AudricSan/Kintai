<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core\Database;

use Illuminate\Database\Capsule\Manager as Capsule;
use kintai\Core\Cron\CronJobInterface;
use kintai\Core\Cron\CronRunner;
use kintai\Core\Database\ReadMemo;
use kintai\Core\Repositories\CronTokenRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Repositories\DatabaseRoleAssignmentRepository;
use kintai\Core\Repositories\DatabaseRoleRepository;
use kintai\Core\Repositories\DatabaseUserShiftTypeRateRepository;
use PHPUnit\Framework\TestCase;

final class ReadMemoTest extends TestCase
{
    private Capsule $db;

    protected function setUp(): void
    {
        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('role_permissions', function ($table) {
            $table->integer('role_id');
            $table->string('permission_key');
            $table->string('scope')->default('local');
        });
        $schema->create('role_assignments', function ($table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->integer('role_id');
            $table->string('scope_type');
            $table->integer('scope_id')->nullable();
            $table->string('created_at')->nullable();
        });
        $schema->create('user_shift_type_rates', function ($table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->integer('shift_type_id');
            $table->float('hourly_rate');
        });
        for ($user = 1; $user <= 20; $user++) {
            $this->db->table('user_shift_type_rates')->insert(['user_id' => $user, 'shift_type_id' => 1, 'hourly_rate' => 1000 + $user]);
        }
        $this->db->table('role_permissions')->insert(['role_id' => 3, 'permission_key' => 'shifts.update']);
        $this->db->getConnection()->enableQueryLog();
    }

    protected function tearDown(): void
    {
        ReadMemo::stop();
    }

    private function queries(): int
    {
        return count($this->db->getConnection()->getQueryLog());
    }

    public function testSameReadHitsTheDatabaseOnce(): void
    {
        ReadMemo::start($this->db->getConnection());
        $roles = new DatabaseRoleRepository();

        $this->assertSame(['shifts.update'], $roles->getPermissions(3));
        $this->assertSame(['shifts.update'], $roles->getPermissions(3));
        $this->assertSame([], $roles->getGlobalPermissionKeys(3));
        $this->assertSame(2, $this->queries());
    }

    public function testInactiveOutsideAWebRequest(): void
    {
        $roles = new DatabaseRoleRepository();
        $roles->getPermissions(3);
        $roles->getPermissions(3);

        $this->assertSame(2, $this->queries());
    }

    public function testCronJobCalledByUrlReadsTheDatabaseAgain(): void
    {
        $tokens = $this->createStub(CronTokenRepositoryInterface::class);
        $tokens->method('findByToken')->willReturn(['id' => 1, 'job_name' => 'essai']);
        $runner = new CronRunner($tokens);
        $runner->register(new class implements CronJobInterface {
            public function getName(): string
            {
                return 'essai';
            }

            public function run(Request $request): Response
            {
                $roles = new DatabaseRoleRepository();
                $roles->getPermissions(3);
                $roles->getPermissions(3);
                return Response::json([]);
            }
        });
        ReadMemo::start($this->db->getConnection());

        $_GET['token'] = 'jeton';
        try {
            $runner->run('essai', new Request());
        } finally {
            unset($_GET['token']);
        }

        $this->assertSame(2, $this->queries());
    }

    public function testManyUsersAreReadInBulkWithTheSameResult(): void
    {
        $rates = new DatabaseUserShiftTypeRateRepository();
        $expected = [];
        for ($user = 1; $user <= 22; $user++) {
            $expected[$user] = $rates->findByUser($user);
        }
        $this->db->getConnection()->flushQueryLog();

        ReadMemo::start($this->db->getConnection());
        $actual = [];
        for ($user = 1; $user <= 22; $user++) {
            $actual[$user] = $rates->findByUser($user);
        }

        $this->assertSame($expected, $actual);
        $this->assertSame([], $actual[22]);
        $this->assertSame(6, $this->queries());
    }

    public function testRevokedRoleIsSeenAtOnce(): void
    {
        ReadMemo::start($this->db->getConnection());
        $assignments = new DatabaseRoleAssignmentRepository();
        $row = $assignments->assign(7, 3, 'store', 1);
        $this->assertCount(1, $assignments->findByUser(7));

        $assignments->revoke((int) $row['id']);

        $this->assertSame([], $assignments->findByUser(7));
    }

    public function testWriteMadeOutsideTheRepositoryIsSeen(): void
    {
        ReadMemo::start($this->db->getConnection());
        $roles = new DatabaseRoleRepository();
        $roles->getPermissions(3);

        $this->db->table('role_permissions')->where('role_id', 3)->delete();

        $this->assertSame([], $roles->getPermissions(3));
    }

    public function testRolledBackWriteLeavesNothingBehind(): void
    {
        ReadMemo::start($this->db->getConnection());
        $roles = new DatabaseRoleRepository();
        $connection = $this->db->getConnection();

        $connection->beginTransaction();
        $this->db->table('role_permissions')->insert(['role_id' => 3, 'permission_key' => 'employees.delete']);
        $this->assertContains('employees.delete', $roles->getPermissions(3));
        $connection->rollBack();

        $this->assertSame(['shifts.update'], $roles->getPermissions(3));
    }
}
