<?php
declare(strict_types=1);

namespace kintai\Core\Repositories;

use kintai\Core\Database\ReadMemo;
use kintai\Domain\Eloquent\UserShiftTypeRate as EloquentUserShiftTypeRate;

final class DatabaseUserShiftTypeRateRepository implements UserShiftTypeRateRepositoryInterface
{
    public function __construct() {}

    public function findById(int $id): ?array
    {
        $record = EloquentUserShiftTypeRate::find($id);
        return $record ? $record->toArray() : null;
    }

    public function findByUser(int $userId): array
    {
        return ReadMemo::grouped(
            'user_shift_type_rates.user',
            $userId,
            static fn(): array => EloquentUserShiftTypeRate::where('user_id', $userId)->orderBy('id')->get()->toArray(),
            static function (): array {
                $byUser = [];
                foreach (EloquentUserShiftTypeRate::orderBy('id')->get()->toArray() as $row) {
                    $byUser[(int) $row['user_id']][] = $row;
                }
                return $byUser;
            },
            []
        );
    }

    public function findByShiftType(int $shiftTypeId): array
    {
        return EloquentUserShiftTypeRate::where('shift_type_id', $shiftTypeId)->get()->toArray();
    }

    public function findRate(int $userId, int $shiftTypeId): ?array
    {
        $record = EloquentUserShiftTypeRate::where('user_id', $userId)
            ->where('shift_type_id', $shiftTypeId)
            ->first();
        return $record ? $record->toArray() : null;
    }

    public function save(array $data): array
    {
        if (!empty($data['id'])) {
            $record = EloquentUserShiftTypeRate::findOrFail((int) $data['id']);
            $record->fill($data);
            $record->save();
        } else {
            $record = EloquentUserShiftTypeRate::create($data);
        }
        return $record->toArray();
    }

    public function delete(int $id): int
    {
        $record = EloquentUserShiftTypeRate::find($id);
        return $record ? ($record->delete() ? 1 : 0) : 0;
    }
}
