<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Exceptions\ValidationException;
use kintai\Core\Repositories\AvailabilityRepositoryInterface;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Services\AvailabilityGuard;
use kintai\Core\Services\NotificationService;
use kintai\Core\Services\ShiftWriter;
use kintai\Tests\Support\FakeAbsenceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Règles communes à tous les enregistrements de shift. Employé 5 : membre du magasin 1, ancien membre du 2. */
final class ShiftWriterTest extends TestCase
{
    private const SHIFT = [
        'id' => 9, 'store_id' => 1, 'user_id' => 5, 'shift_date' => '2026-08-03', 'start_time' => '09:00', 'end_time' => '17:00',
        'pause_minutes' => 60, 'duration_minutes' => 480, 'is_open' => 0, 'shift_type_id' => 3, 'updated_at' => '2026-01-01 00:00:00',
    ];

    /** @var list<array{int, string}> */
    private array $notified = [];
    /** @var array<string, mixed> */
    private array $savedData = [];

    protected function tearDown(): void
    {
        FakeAbsenceProvider::register([]);
    }

    private function writer(): ShiftWriter
    {
        $shifts = $this->createStub(ShiftRepositoryInterface::class);
        $shifts->method('save')->willReturnCallback(function (array $data): array {
            $this->savedData = $data;
            return $data + ['id' => 42];
        });
        $members = $this->createStub(StoreUserRepositoryInterface::class);
        $members->method('findMembership')->willReturnCallback(
            static fn(int $store, int $user): ?array => $user === 5 && $store <= 2 ? ['id' => 1, 'is_active' => $store === 1 ? 1 : 0] : null,
        );
        $availabilities = $this->createStub(AvailabilityRepositoryInterface::class);
        $availabilities->method('findByUserAndStore')->willReturn([['day_of_week' => 7, 'is_available' => 0]]);
        $notifs = $this->createStub(NotificationService::class);
        $notifs->method('notify')->willReturnCallback(function (int $userId, string $type): void {
            $this->notified[] = [$userId, $type];
        });

        return new ShiftWriter(
            $shifts,
            $this->createConfiguredStub(ShiftTypeRepositoryInterface::class, ['findActive' => [
                ['id' => 7, 'name' => 'Nuit', 'start_time' => '20:00', 'end_time' => '06:00', 'hourly_rate' => 1000.0],
            ]]),
            $this->createStub(StoreRepositoryInterface::class),
            $members,
            $this->createStub(UserRepositoryInterface::class),
            new AvailabilityGuard($availabilities),
            $notifs,
        );
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidFields(): array
    {
        return [
            'date impossible'   => [['shift_date' => '2026-02-30']],
            'date vide'         => [['shift_date' => '']],
            'date non ISO'      => [['shift_date' => '03/08/2026']],
            'heure impossible'  => [['start_time' => '25:00']],
            'heure en texte'    => [['end_time' => 'midi']],
            'pause négative'    => [['pause_minutes' => -5]],
            'type inattendu'    => [['start_time' => ['09:00']]],
        ];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidFields')]
    public function testInvalidDatesAndTimesAreNeverSaved(array $fields): void
    {
        $writer = $this->writer();
        foreach ([fn() => $writer->create($fields + self::SHIFT), fn() => $writer->update(self::SHIFT, $fields)] as $write) {
            try {
                $write();
                $this->fail('Enregistrement accepté.');
            } catch (ValidationException) {
                $this->assertSame([], $this->savedData);
            }
        }
    }

    public function testAMissingDateIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        $this->writer()->create(['store_id' => 1, 'start_time' => '09:00', 'end_time' => '17:00']);
    }

    public function testANightShiftEndsTheNextDay(): void
    {
        $saved = $this->writer()->create(['store_id' => 1, 'user_id' => 5, 'shift_date' => '2026-08-31', 'start_time' => '22:00:00', 'end_time' => '05:00']);

        $this->assertSame('22:00', $saved['start_time']);
        $this->assertSame(420, $saved['duration_minutes']);
        $this->assertSame(1, $saved['cross_midnight']);
        $this->assertSame('2026-08-31 22:00:00', $saved['starts_at']);
        $this->assertSame('2026-09-01 05:00:00', $saved['ends_at']);
        $this->assertSame(7, $saved['shift_type_id']);
        $this->assertSame([[5, 'shift_assigned']], $this->notified);
    }

    public function testAnOpenShiftHasNoEmployeeAndNotifiesNobody(): void
    {
        $saved = $this->writer()->create(['store_id' => 1, 'user_id' => 5, 'is_open' => 1, 'shift_date' => '2026-08-03', 'start_time' => '09:00', 'end_time' => '17:00']);

        $this->assertNull($saved['user_id']);
        $this->assertSame([], $this->notified);
    }

    /** @return array<string, array{array<string, mixed>, list<array{int, string}>}> */
    public static function changes(): array
    {
        return [
            'heure déplacée'   => [['start_time' => '10:00'], [[5, 'shift_updated']]],
            'autre jour'       => [['shift_date' => '2026-08-04'], [[5, 'shift_updated']]],
            'autre employé'    => [['user_id' => 6, 'start_time' => '10:00'], [[6, 'shift_assigned']]],
            'note seulement'   => [['notes' => 'x'], []],
            'mêmes horaires'   => [['start_time' => '09:00', 'end_time' => '17:00'], []],
            'remis à la bourse' => [['is_open' => 1], []],
        ];
    }

    /**
     * @param array<string, mixed>          $changes
     * @param list<array{int, string}> $expected
     */
    #[DataProvider('changes')]
    public function testTheEmployeeIsToldOnlyAboutWhatMatters(array $changes, array $expected): void
    {
        $this->writer()->update(self::SHIFT, $changes);

        $this->assertSame($expected, $this->notified);
    }

    public function testASilentWriteNotifiesNobody(): void
    {
        $this->writer()->create(array_diff_key(self::SHIFT, ['id' => 1]), notify: false);
        $this->writer()->update(self::SHIFT, ['start_time' => '10:00'], notify: false);

        $this->assertSame([], $this->notified);
    }

    /** Une modification partielle n'écrit que ce qui change : updated_at reste géré par le dépôt, le type choisi est gardé. */
    public function testAPartialUpdateWritesOnlyWhatChanges(): void
    {
        $this->writer()->update(self::SHIFT, ['notes' => 'x']);

        $this->assertSame(['notes' => 'x', 'id' => 9], $this->savedData);
    }

    public function testAnEmployeeOutsideTheStoreMustBeConfirmed(): void
    {
        $writer = $this->writer();

        $this->assertNull($writer->warning(self::SHIFT));
        $this->assertSame('not_store_member', $writer->warning(['user_id' => 6] + self::SHIFT)['code'] ?? null);
        $this->assertSame('not_store_member', $writer->warning(['store_id' => 2] + self::SHIFT)['code'] ?? null, 'ancien membre');
        $this->assertNull($writer->warning(['is_open' => 1, 'user_id' => 6] + self::SHIFT));
        // Un ancien shift déjà dans ce cas reste modifiable sans confirmation.
        $old = ['user_id' => 6] + self::SHIFT;
        $this->assertNull($writer->warning(['start_time' => '10:00'] + $old, $old));
    }

    public function testAnUnavailableMemberMustBeConfirmed(): void
    {
        $this->assertSame('availability_conflict', $this->writer()->warning(['shift_date' => '2026-08-02'] + self::SHIFT)['code'] ?? null);
    }

    /** Début = fin : 0 minute, le même jour, comme les shifts déjà enregistrés ainsi. */
    public function testEqualStartAndEndMeansZeroMinutes(): void
    {
        $saved = $this->writer()->update(self::SHIFT, ['end_time' => '09:00']);

        $this->assertSame(0, $saved['duration_minutes']);
        $this->assertSame(0, $saved['cross_midnight']);
    }

    /** Timeline et API : un congé approuvé ne se force pas, un avertissement si. */
    public function testOnlyAWarningCanBeForced(): void
    {
        $writer  = $this->writer();
        $outside = ['user_id' => 6] + self::SHIFT;
        $this->assertSame('not_store_member', $writer->refusal($outside, null, false)['code'] ?? null);
        $this->assertNull($writer->refusal($outside, null, true));

        FakeAbsenceProvider::register([['user_id' => 5, 'status' => 'approved', 'start_date' => '2026-08-01', 'end_date' => '2026-08-05']]);
        $this->assertSame(['error' => 'shift_timeoff_conflict'], $writer->refusal(self::SHIFT, null, true));
        $this->assertNull($writer->refusal(['shift_date' => '2026-08-06'] + self::SHIFT, self::SHIFT, false));
    }

    public function testDeletingNotifiesTheEmployee(): void
    {
        $this->writer()->delete(self::SHIFT);

        $this->assertSame([[5, 'shift_deleted']], $this->notified);
    }
}
