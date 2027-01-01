<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Controller\Web;

use kintai\Core\Auth\PermissionService;
use kintai\Core\Repositories\ImportAliasRepositoryInterface;
use kintai\Core\Repositories\RoleAssignmentRepositoryInterface;
use kintai\Core\Repositories\RoleRepositoryInterface;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\RoleAssignmentSyncService;
use kintai\UI\Controller\Web\Scheduling\AdminShiftImportController;
use kintai\UI\ViewRenderer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__, 4));
}

/**
 * L'import Excel matche les noms de la feuille aux employés existants. Deux
 * employés de magasins différents peuvent partager le même nom de famille ;
 * la correspondance automatique ne doit porter que sur les membres du magasin
 * courant, sous peine d'assigner un shift au mauvais utilisateur.
 */
final class AdminShiftImportControllerTest extends TestCase
{
    private StoreUserRepositoryInterface&Stub $storeUsers;
    private UserRepositoryInterface&Stub $users;
    private ShiftRepositoryInterface&Stub $shifts;
    private StoreRepositoryInterface&Stub $stores;
    private ShiftTypeRepositoryInterface&Stub $shiftTypes;
    private ImportAliasRepositoryInterface&Stub $importAliases;
    private ?AdminShiftImportController $controller = null;

    protected function setUp(): void
    {
        $this->storeUsers = $this->createStub(StoreUserRepositoryInterface::class);
        $this->users = $this->createStub(UserRepositoryInterface::class);
        $this->shifts = $this->createStub(ShiftRepositoryInterface::class);
        $this->stores = $this->createStub(StoreRepositoryInterface::class);
        $this->shiftTypes = $this->createStub(ShiftTypeRepositoryInterface::class);
        $this->importAliases = $this->createStub(ImportAliasRepositoryInterface::class);
    }

    /** Objet testé, construit à la première utilisation : un test peut d'abord remplacer un bouchon par un mock. */
    private function controller(): AdminShiftImportController
    {
        if ($this->controller === null) {
            $roleSync = new RoleAssignmentSyncService(
                $this->createStub(RoleRepositoryInterface::class),
                $this->createStub(RoleAssignmentRepositoryInterface::class),
            );
            $this->controller = new AdminShiftImportController(
                new ViewRenderer(sys_get_temp_dir()),
                $this->users,
                $this->stores,
                $this->shifts,
                $this->shiftTypes,
                $this->storeUsers,
                new AuditLogger(),
                $this->importAliases,
                $roleSync,
                $this->writer($this->shifts),
            );
        }

        return $this->controller;
    }

    public function testResolveEntryUserIdsIgnoresHomonymFromAnotherStore(): void
    {
        $entries = [
            ['staff_name' => 'Dupont'],
        ];

        // Seul l'utilisateur #10 (Dupont Jean) est membre du magasin courant ;
        // #20 (Dupont Marie) est un homonyme d'un autre magasin et ne doit
        // jamais être proposé automatiquement.
        $storeMembers = [
            ['id' => 10, 'last_name' => 'Dupont', 'first_name' => 'Jean', 'display_name' => 'Dupont'],
        ];

        $method = new \ReflectionMethod($this->controller(), 'resolveEntryUserIds');
        $method->setAccessible(true);
        $resolved = $method->invoke($this->controller(), $entries, $storeMembers, []);

        $this->assertSame(10, $resolved[0]['user_id']);
    }

    public function testResolveEntryUserIdsLeavesUnassignedWhenNameOnlyMatchesAnotherStore(): void
    {
        $entries = [
            ['staff_name' => 'Martin'],
        ];

        // Aucun "Martin" dans ce magasin : même si un "Martin" existe ailleurs
        // dans l'application, il ne doit pas être auto-assigné ici.
        $storeMembers = [
            ['id' => 10, 'last_name' => 'Dupont', 'first_name' => 'Jean', 'display_name' => 'Dupont'],
        ];

        $method = new \ReflectionMethod($this->controller(), 'resolveEntryUserIds');
        $method->setAccessible(true);
        $resolved = $method->invoke($this->controller(), $entries, $storeMembers, []);

        $this->assertSame(0, $resolved[0]['user_id']);
    }

    public function testResolveEntryUserIdsFallsBackToStoreScopedAlias(): void
    {
        $entries = [
            ['staff_name' => 'M. Dupont (surnom)'],
        ];

        $resolved = (new \ReflectionMethod($this->controller(), 'resolveEntryUserIds'))
            ->invoke($this->controller(), $entries, [], ['m. dupont (surnom)' => 10]);

        $this->assertSame(10, $resolved[0]['user_id']);
    }

    public function testStoreMemberIdsReturnsUserIdsOfStoreMembership(): void
    {
        $this->storeUsers = $this->createMock(StoreUserRepositoryInterface::class);
        $this->storeUsers->expects($this->atLeastOnce())->method('findByStore')->with(1)->willReturn([
            ['id' => 1, 'store_id' => 1, 'user_id' => 10],
            ['id' => 2, 'store_id' => 1, 'user_id' => 11],
        ]);

        $method = new \ReflectionMethod($this->controller(), 'storeMemberIds');
        $method->setAccessible(true);
        $ids = $method->invoke($this->controller(), 1);

        $this->assertSame([10, 11], $ids);
    }

    public function testActiveStoreMembersExcludesTombstonesAndInactiveUsers(): void
    {
        $this->storeUsers->method('findByStore')->with(1)->willReturn([
            ['user_id' => 10],
            ['user_id' => 11],
            ['user_id' => 12],
        ]);
        $this->users->method('findAll')->willReturn([
            ['id' => 10, 'is_active' => 1, 'deleted_at' => null],
            ['id' => 11, 'is_active' => 0, 'deleted_at' => null],
            ['id' => 12, 'is_active' => 1, 'deleted_at' => '2026-11-03 10:00:00'],
        ]);

        $method = new \ReflectionMethod($this->controller(), 'activeStoreMembers');
        $method->setAccessible(true);

        $this->assertSame([10], array_column($method->invoke($this->controller(), 1), 'id'));
    }

    public function testFilterImportAliasesDeletesReferencesToNonMembers(): void
    {
        $this->importAliases = $this->createMock(ImportAliasRepositoryInterface::class);
        $this->importAliases->expects($this->once())->method('deleteAlias')->with(1, 'old name');
        $method = new \ReflectionMethod($this->controller(), 'filterImportAliases');
        $method->setAccessible(true);

        $aliases = $method->invoke($this->controller(), 1, ['old name' => 90, 'valid name' => 10], [
            ['id' => 10],
        ]);

        $this->assertSame(['valid name' => 10], $aliases);
    }

    public function testFilterImportAliasesRejectsCaseInsensitiveAmbiguity(): void
    {
        $method = new \ReflectionMethod($this->controller(), 'filterImportAliases');
        $method->setAccessible(true);

        $aliases = $method->invoke($this->controller(), 1, ['Name' => 10, ' name ' => 11], [
            ['id' => 10],
            ['id' => 11],
        ]);

        $this->assertSame([], $aliases);
    }

    public function testConfirmImportTransfersExactShiftFromTombstoneToActiveSelectedUser(): void
    {
        $this->storeUsers->method('findByStore')->with(1)->willReturn([['user_id' => 20]]);
        $this->users->method('findAll')->willReturn([
            ['id' => 20, 'is_active' => 1, 'deleted_at' => null],
        ]);
        $this->users->method('findById')->with(10)->willReturn([
            'id' => 10, 'is_active' => 0, 'deleted_at' => '2026-11-03 10:00:00',
        ]);
        $this->stores->method('getImportSettings')->with(1)->willReturn([]);
        $this->shiftTypes->method('findActive')->with(1)->willReturn([]);
        $this->shifts = $this->createMock(ShiftRepositoryInterface::class);
        $this->shifts->method('findByDate')->with(1, '2026-11-04')->willReturn([
            [
                'id' => 42, 'user_id' => 10, 'store_id' => 1, 'shift_date' => '2026-11-04',
                'start_time' => '09:00', 'end_time' => '17:00', 'deleted_at' => null,
            ],
        ]);
        $this->shifts->method('findByUserAndDate')->with(20, 1, '2026-11-04')->willReturn([]);
        $this->shifts->method('findByUser')->with(20)->willReturn([]);
        $this->shifts->expects($this->once())->method('save')->with($this->callback(
            static fn(array $shift): bool => ($shift['id'] ?? null) === 42
                && ($shift['user_id'] ?? null) === 20
        ));
        $this->importAliases = $this->createMock(ImportAliasRepositoryInterface::class);
        $this->importAliases->method('transaction')->willReturnCallback(
            static fn(callable $callback): mixed => $callback()
        );
        $this->importAliases->expects($this->once())->method('upsert')->with(1, 'new name', 20);

        $_POST = [
            'store_id' => '1',
            'confirm_month' => '1',
            'shifts_json' => json_encode([[
                'date' => '2026-11-04',
                'staff_name' => 'New Name',
                'start_time' => '09:00',
                'end_time' => '17:00',
                'user_id' => '20',
                'skip' => '0',
            ]], JSON_THROW_ON_ERROR),
        ];
        $request = new Request();
        $request->setAttribute('managed_store_ids', null);

        $this->assertSame(302, $this->controller()->confirmImport($request)->status());
    }

    public function testConfirmImportDoesNotTransferExactShiftFromAnotherActiveEmployee(): void
    {
        $this->storeUsers->method('findByStore')->with(1)->willReturn([['user_id' => 20]]);
        $this->users->method('findAll')->willReturn([
            ['id' => 20, 'is_active' => 1, 'deleted_at' => null],
        ]);
        $this->users->method('findById')->with(10)->willReturn([
            'id' => 10, 'is_active' => 1, 'deleted_at' => null,
        ]);
        $this->stores->method('getImportSettings')->with(1)->willReturn([]);
        $this->shiftTypes->method('findActive')->with(1)->willReturn([]);
        $this->shifts = $this->createMock(ShiftRepositoryInterface::class);
        $this->shifts->method('findByDate')->with(1, '2026-11-04')->willReturn([
            [
                'id' => 42, 'user_id' => 10, 'store_id' => 1, 'shift_date' => '2026-11-04',
                'start_time' => '09:00', 'end_time' => '17:00', 'deleted_at' => null,
            ],
        ]);
        $this->shifts->method('findByUserAndDate')->with(20, 1, '2026-11-04')->willReturn([]);
        $this->shifts->method('findByUser')->with(20)->willReturn([]);
        $this->shifts->expects($this->never())->method('save');
        $this->importAliases = $this->createMock(ImportAliasRepositoryInterface::class);
        $this->importAliases->method('transaction')->willReturnCallback(
            static fn(callable $callback): mixed => $callback()
        );
        $this->importAliases->expects($this->once())->method('upsert')->with(1, 'new name', 20);

        $_POST = [
            'store_id' => '1',
            'confirm_month' => '1',
            'shifts_json' => json_encode([[
                'date' => '2026-11-04',
                'staff_name' => 'New Name',
                'start_time' => '09:00',
                'end_time' => '17:00',
                'user_id' => '20',
                'skip' => '0',
            ]], JSON_THROW_ON_ERROR),
        ];
        $request = new Request();
        $request->setAttribute('managed_store_ids', null);

        $this->assertSame(302, $this->controller()->confirmImport($request)->status());
    }

    public function testConfirmImportAcceptsTimesWithSeconds(): void
    {
        $this->storeUsers->method('findByStore')->willReturn([['user_id' => 20]]);
        $this->users->method('findAll')->willReturn([['id' => 20, 'is_active' => 1, 'deleted_at' => null]]);
        $this->stores->method('getImportSettings')->willReturn([]);
        $this->shiftTypes->method('findActive')->willReturn([]);
        $this->shifts = $this->createMock(ShiftRepositoryInterface::class);
        $this->shifts->expects($this->once())->method('save')
            ->with($this->callback(static fn(array $d): bool => $d['start_time'] === '22:00' && $d['ends_at'] === '2026-11-05 06:00:00' && $d['duration_minutes'] === 480))
            ->willReturnArgument(0);
        $this->importAliases->method('transaction')->willReturnCallback(static fn(callable $callback): mixed => $callback());

        $_POST = ['store_id' => '1', 'confirm_month' => '1', 'shifts_json' => json_encode([
            ['date' => '2026-11-04', 'staff_name' => 'A', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'user_id' => '20', 'skip' => '0'],
        ], JSON_THROW_ON_ERROR)];
        $request = new Request();
        $request->setAttribute('managed_store_ids', null);

        $this->assertSame(302, $this->controller()->confirmImport($request)->status());
    }

    /** Heure illisible : la ligne est ignorée, et le shift déjà enregistré ce jour-là n'est pas supprimé. */
    public function testConfirmImportSkipsAnUnreadableTimeAndKeepsTheExistingShift(): void
    {
        $this->storeUsers->method('findByStore')->willReturn([['user_id' => 20]]);
        $this->users->method('findAll')->willReturn([['id' => 20, 'is_active' => 1, 'deleted_at' => null]]);
        $this->stores->method('getImportSettings')->willReturn([]);
        $this->shiftTypes->method('findActive')->willReturn([]);
        $this->shifts = $this->createMock(ShiftRepositoryInterface::class);
        $this->shifts->method('findByUser')->willReturn([['id' => 42, 'store_id' => 1, 'shift_date' => '2026-11-04']]);
        $this->shifts->expects($this->never())->method('save');
        $this->shifts->expects($this->never())->method('delete');
        $this->importAliases->method('transaction')->willReturnCallback(static fn(callable $callback): mixed => $callback());

        $_POST = ['store_id' => '1', 'confirm_month' => '1', 'shifts_json' => json_encode([
            ['date' => '2026-11-04', 'staff_name' => 'A', 'start_time' => '9h', 'end_time' => '17:00', 'user_id' => '20', 'skip' => '0'],
        ], JSON_THROW_ON_ERROR)];
        $request = new Request();
        $request->setAttribute('managed_store_ids', null);

        $this->assertSame(302, $this->controller()->confirmImport($request)->status());
    }

    // ── Purge limitée au mois, confirmations ─────────────────────────────────

    /** @param list<array<string, mixed>> $existing shifts existants de l'employé 20 (magasin 1) */
    private function prepareConfirm(array $existing): \PHPUnit\Framework\MockObject\MockObject
    {
        $this->storeUsers->method('findByStore')->willReturn([['user_id' => 20]]);
        $this->users->method('findAll')->willReturn([['id' => 20, 'is_active' => 1, 'deleted_at' => null]]);
        $this->stores->method('getImportSettings')->willReturn([]);
        $this->shiftTypes->method('findActive')->willReturn([]);
        $this->shifts = $this->createMock(ShiftRepositoryInterface::class);
        $this->shifts->method('findByUser')->willReturn($existing);
        $this->shifts->method('findByDate')->willReturn([]);
        $this->shifts->method('findByUserAndDate')->willReturn([]);
        $this->shifts->method('save')->willReturnArgument(0);
        $this->importAliases->method('transaction')->willReturnCallback(static fn(callable $callback): mixed => $callback());

        return $this->shifts;
    }

    /** @param list<string> $dates */
    private function postImport(array $dates, array $extra = []): \kintai\Core\Response
    {
        $rows = array_map(static fn(string $d): array => [
            'date' => $d, 'staff_name' => 'A', 'start_time' => '09:00', 'end_time' => '17:00', 'user_id' => '20', 'skip' => '0',
        ], $dates);
        $_POST = ['store_id' => '1', 'shifts_json' => json_encode($rows, JSON_THROW_ON_ERROR)] + $extra;
        $request = new Request();
        $request->setAttribute('managed_store_ids', null);

        return $this->controller()->confirmImport($request);
    }

    private static function existing(int $id, string $date): array
    {
        return ['id' => $id, 'store_id' => 1, 'user_id' => 20, 'shift_date' => $date, 'start_time' => '10:00', 'end_time' => '12:00'];
    }

    public function testPurgeOnASingleMonthKeepsTheFormerBehaviour(): void
    {
        $shifts = $this->prepareConfirm([
            self::existing(1, '2027-01-05'), // dans la plage du mois, non couvert : supprimé
            self::existing(2, '2027-01-20'), // après la dernière date importée : conservé
            self::existing(3, '2026-07-01'), // autre mois : conservé
            self::existing(4, '2027-01-10'), // couvert : conservé
        ]);
        $deleted = [];
        $shifts->method('delete')->willReturnCallback(static function (int $id) use (&$deleted): int { $deleted[] = $id; return 1; });

        $this->postImport(['2027-01-03', '2027-01-10'], ['confirm_month' => '1']);

        $this->assertSame([1], $deleted);
    }

    public function testStrayDatesInAnotherYearDoNotPurgeTheMonthsInBetween(): void
    {
        $existing = [];
        foreach (['2026-07-15', '2026-08-15', '2026-09-15', '2026-10-15', '2026-11-15', '2026-12-15'] as $i => $d) {
            $existing[] = self::existing($i + 1, $d);
        }
        $shifts = $this->prepareConfirm($existing);
        $shifts->expects($this->never())->method('delete');

        $response = $this->postImport(['2026-01-03', '2027-01-03', '2027-01-04'], ['confirm_month' => '1']);

        $this->assertStringContainsString('success=imported', $response->headers()['Location']);
    }

    public function testRiskyDeletionWithoutConfirmationWritesNothing(): void
    {
        $shifts = $this->prepareConfirm([self::existing(1, '2026-12-28')]); // mois non principal
        $shifts->expects($this->never())->method('delete');
        $shifts->expects($this->never())->method('save');

        $response = $this->postImport(['2026-12-27', '2026-12-30', '2027-01-03', '2027-01-04', '2027-01-05'], ['confirm_month' => '1']);

        $this->assertStringContainsString('/admin/shifts/import?error=deletions', $response->headers()['Location']);
    }

    public function testRiskyDeletionWithConfirmationIsApplied(): void
    {
        $shifts = $this->prepareConfirm([self::existing(1, '2026-12-28')]);
        $shifts->expects($this->once())->method('delete')->with(1);

        $response = $this->postImport(['2026-12-27', '2026-12-30', '2027-01-03', '2027-01-04', '2027-01-05'], ['confirm_month' => '1', 'confirm_deletions' => '1']);

        $this->assertStringContainsString('success=imported', $response->headers()['Location']);
    }

    public function testMoreThanTwentyDeletionsInTheMainMonthIsRisky(): void
    {
        $existing = [];
        for ($d = 2; $d <= 25; $d++) { $existing[] = self::existing($d, sprintf('2027-01-%02d', $d)); }
        $shifts = $this->prepareConfirm($existing);
        $shifts->expects($this->never())->method('delete');

        $response = $this->postImport(['2027-01-01', '2027-01-26'], ['confirm_month' => '1']);

        $this->assertStringContainsString('error=deletions', $response->headers()['Location']);
    }

    /** L'aperçu (importScope + obsoleteShiftsToDelete) et la confirmation comptent les mêmes suppressions. */
    public function testPreviewCountEqualsTheNumberOfShiftsReallyDeleted(): void
    {
        $existing = [self::existing(1, '2026-12-28'), self::existing(2, '2027-01-06'), self::existing(3, '2026-08-01')];
        $shifts = $this->prepareConfirm($existing);
        $deleted = [];
        $shifts->method('delete')->willReturnCallback(static function (int $id) use (&$deleted): int { $deleted[] = $id; return 1; });
        $dates = ['2026-12-27', '2026-12-30', '2027-01-03', '2027-01-04', '2027-01-09'];

        $rows    = array_map(static fn(string $d): array => ['date' => $d, 'user_id' => 20], $dates);
        $scope   = (new \ReflectionMethod($this->controller(), 'importScope'))->invoke($this->controller(), $rows, 1);
        $preview = (new \ReflectionMethod($this->controller(), 'obsoleteShiftsToDelete'))->invoke($this->controller(), 1, $scope['covered']);

        $this->postImport($dates, ['confirm_month' => '1', 'confirm_deletions' => '1']);

        $this->assertCount(2, $preview);
        $this->assertCount(count($preview), $deleted);
    }

    // ── Mois importé : case de confirmation recalculée côté serveur ──────────

    private const TEST_STORE = 987;

    /** @var list<string> */
    private array $cleanup = [];

    private function backupFile(string $name, ?callable $fill = null): string
    {
        $dir = BASE_PATH . '/storage/uploads/' . self::TEST_STORE;
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        $path = $dir . '/' . $name;
        if ($fill === null) {
            file_put_contents($path, '');
        } else {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $book->getActiveSheet()->setTitle('2701');
            $fill($book->getActiveSheet());
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
        }
        $this->cleanup[] = $path;

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $f) { @unlink($f); }
        @rmdir(BASE_PATH . '/storage/uploads/' . self::TEST_STORE);
    }

    private function needsMonthConfirmation(array $post): bool
    {
        $_POST = ['store_id' => (string) self::TEST_STORE] + $post;
        $this->stores->method('getImportSettings')->willReturn([]);
        return (new \ReflectionMethod($this->controller(), 'monthNeedsConfirmation'))
            ->invoke($this->controller(), new Request(), self::TEST_STORE);
    }

    public function testMonthFromFileNameNeedsNoConfirmation(): void
    {
        $name = 'Upload_2026_12_31_120000-File(２０２７０１).xlsx';
        $this->backupFile($name);
        $this->assertFalse($this->needsMonthConfirmation(['backup_name' => $name, 'month_source' => 'estimated']));
    }

    public function testManualMonthNeedsNoConfirmation(): void
    {
        $this->assertFalse($this->needsMonthConfirmation(['month_source' => 'manual', 'target_month' => '2027-01']));
    }

    public function testForgedFilenameSourceWithoutValidBackupNeedsConfirmation(): void
    {
        $this->assertTrue($this->needsMonthConfirmation(['month_source' => 'filename', 'target_month' => '2027-01', 'backup_name' => '../x.xlsx']));
        $this->assertTrue($this->needsMonthConfirmation([]));
    }

    public function testEstimatedMonthWithDayOnlyCellsNeedsConfirmation(): void
    {
        $name = 'Upload_2026_12_31_120000-File(plain).xlsx';
        $this->backupFile($name, static fn($sheet) => $sheet->setCellValue('A3', 3));
        $this->assertTrue($this->needsMonthConfirmation(['backup_name' => $name]));
    }

    public function testEstimatedMonthWithFullDatesInTheRightYearNeedsNoConfirmation(): void
    {
        $name   = 'Upload_2026_12_31_120000-File(plain).xlsx';
        $serial = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime(date('Y-m-15')));
        $this->backupFile($name, static fn($sheet) => $sheet->setCellValue('A3', $serial));
        $this->assertFalse($this->needsMonthConfirmation(['backup_name' => $name]));
    }

    public function testConfirmImportRequiresMonthConfirmationWhenDoubtful(): void
    {
        $shifts = $this->prepareConfirm([]);
        $shifts->expects($this->never())->method('save');

        $response = $this->postImport(['2027-01-03']);

        $this->assertStringContainsString('/admin/shifts/import?error=month', $response->headers()['Location']);
    }

    public function testResolveBackupRejectsTraversalAndOtherStores(): void
    {
        $name    = 'Upload_2026_12_31_120000-File(a).xlsx';
        $path    = $this->backupFile($name);
        $resolve = new \ReflectionMethod($this->controller(), 'resolveBackup');

        $this->assertSame([$path, 'a.xlsx'], $resolve->invoke(null, self::TEST_STORE, $name));
        $this->assertNull($resolve->invoke(null, self::TEST_STORE + 1, $name));
        $this->assertNull($resolve->invoke(null, self::TEST_STORE, '../' . $name));
        $this->assertNull($resolve->invoke(null, self::TEST_STORE, '..\\..\\config\\database.php'));
        $this->assertNull($resolve->invoke(null, self::TEST_STORE, 'Upload_2026_12_31_120000-File(a).php'));
    }

    private function writer(ShiftRepositoryInterface $shifts): \kintai\Core\Services\ShiftWriter
    {
        return new \kintai\Core\Services\ShiftWriter(
            $shifts,
            $this->createStub(\kintai\Core\Repositories\ShiftTypeRepositoryInterface::class),
            $this->createStub(\kintai\Core\Repositories\StoreRepositoryInterface::class),
            $this->createStub(\kintai\Core\Repositories\StoreUserRepositoryInterface::class),
            $this->createStub(\kintai\Core\Repositories\UserRepositoryInterface::class),
            new \kintai\Core\Services\AvailabilityGuard($this->createStub(\kintai\Core\Repositories\AvailabilityRepositoryInterface::class)),
            $this->createStub(\kintai\Core\Services\NotificationService::class),
        );
    }
}
