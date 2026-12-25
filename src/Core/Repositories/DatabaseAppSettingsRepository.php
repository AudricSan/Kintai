<?php
declare(strict_types=1);

namespace kintai\Core\Repositories;

use kintai\Core\Database\ReadMemo;
use kintai\Domain\Eloquent\AppSetting as EloquentAppSetting;

final class DatabaseAppSettingsRepository implements AppSettingsRepositoryInterface
{
    public function __construct() {}

    public function all(): array
    {
        return ReadMemo::remember('app_settings.all', static function (): array {
            $map = [];
            foreach (EloquentAppSetting::all() as $row) {
                $map[$row['key']] = $row['value'];
            }
            return $map;
        });
    }

    public function get(string $key): ?string
    {
        return ReadMemo::remember("app_settings.$key", static fn(): ?string => EloquentAppSetting::find($key)?->value);
    }

    public function set(string $key, string $value): void
    {
        EloquentAppSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
    }

    public function setMany(array $settings): void
    {
        foreach ($settings as $key => $value) {
            $this->set((string) $key, (string) $value);
        }
    }
}
