<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core\Services;

use PHPUnit\Framework\TestCase;
use kintai\Core\Repositories\AppSettingsRepositoryInterface;
use kintai\Core\Repositories\InstalledBundleRepositoryInterface;
use kintai\Core\Services\AppSettingsService;
use kintai\Core\Services\BackupService;
use kintai\Core\Services\BundleRegistry\BundleCatalogService;
use kintai\Core\Services\GithubUpdateService;
use kintai\Core\Services\NotificationChannelStatus;
use kintai\Core\Services\PlanLimitService;
use kintai\Core\Services\SystemAlertDetectors;
use kintai\Core\Services\SystemNotificationService;
use kintai\Core\Services\UpdateService;

/** Détecteur « copie hors serveur trop ancienne » (backup_offsite_stale). */
final class SystemAlertDetectorsOffsiteTest extends TestCase
{
    private function detect(?string $fetchedAt): ?array
    {
        $settings = [];
        if ($fetchedAt !== null) {
            $settings[SystemNotificationService::BACKUP_FETCHED_KEY] = $fetchedAt;
        }
        $repo = $this->createStub(AppSettingsRepositoryInterface::class);
        $repo->method('all')->willReturn($settings);

        // Seul le réglage est lu par ce détecteur : les autres dépendances (classes finales) ne sont pas touchées.
        $bare = static fn(string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $detectors = new SystemAlertDetectors(
            new AppSettingsService($repo),
            $bare(GithubUpdateService::class),
            $bare(UpdateService::class),
            $bare(BundleCatalogService::class),
            $this->createStub(InstalledBundleRepositoryInterface::class),
            $bare(BackupService::class),
            $bare(NotificationChannelStatus::class),
            $bare(PlanLimitService::class),
        );

        return $detectors->all()['backup_offsite_stale']();
    }

    public function testNothingWhenNeverFetched(): void
    {
        $this->assertNull($this->detect(null));
        $this->assertNull($this->detect(''));
    }

    public function testNothingWhenRecent(): void
    {
        $recent = date('Y-m-d H:i:s', strtotime('-' . (SystemNotificationService::BACKUP_STALE_DAYS - 1) . ' days'));

        $this->assertNull($this->detect($recent));
    }

    public function testAlertWhenOlderThanStaleDays(): void
    {
        $old = date('Y-m-d H:i:s', strtotime('-' . (SystemNotificationService::BACKUP_STALE_DAYS + 1) . ' days'));

        $alert = $this->detect($old);

        $this->assertNotNull($alert);
        $this->assertSame($old, $alert['key']);
        $this->assertSame('/admin/backup', $alert['link']);
        $this->assertSame(SystemNotificationService::BACKUP_STALE_DAYS, $alert['params']['days']);
    }

    public function testTypeIsRegisteredForSystemNotifications(): void
    {
        $this->assertArrayHasKey('backup_offsite_stale', SystemNotificationService::REFERENCE_IDS);
    }
}
