<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core\Cron;

use PHPUnit\Framework\TestCase;
use kintai\Core\Cron\BackupDownloadJob;
use kintai\Core\Repositories\AppSettingsRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Services\AppSettingsService;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\BackupService;
use kintai\Core\Services\SystemNotificationService;

final class BackupDownloadJobTest extends TestCase
{
    private string $tmpDir;

    /** @var list<array<string, string>> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/kintai_backupdl_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/backups', 0775, true);
        putenv('KINTAI_STORAGE_PATH=' . $this->tmpDir);
        $this->saved = [];
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        putenv('KINTAI_STORAGE_PATH');
        foreach (glob($this->tmpDir . '/backups/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir . '/backups');
        rmdir($this->tmpDir);
    }

    private function job(): BackupDownloadJob
    {
        $repo = $this->createStub(AppSettingsRepositoryInterface::class);
        $repo->method('all')->willReturn([]);
        $repo->method('setMany')->willReturnCallback(function (array $values): void {
            $this->saved[] = $values;
        });

        return new BackupDownloadJob(new AuditLogger(), new AppSettingsService($repo), new BackupService());
    }

    private function request(?string $ifNoneMatch = null): Request
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/cron/run/backup-download', 'SCRIPT_NAME' => '/index.php'];
        if ($ifNoneMatch !== null) {
            $_SERVER['HTTP_IF_NONE_MATCH'] = $ifNoneMatch;
        }
        $_GET = $_POST = $_COOKIE = $_FILES = [];

        return new Request();
    }

    private function put(string $name, string $content): void
    {
        file_put_contents($this->tmpDir . '/backups/' . $name, $content);
    }

    public function testGetName(): void
    {
        $this->assertSame('backup-download', $this->job()->getName());
    }

    public function testNoBackupGives404AndRecordsNothing(): void
    {
        $this->put('code_update_20261225_000000_000000.zip', 'code');

        $response = $this->job()->run($this->request());

        $this->assertSame(404, $response->status());
        $this->assertFalse(json_decode($response->body(), true)['ok']);
        $this->assertSame([], $this->saved);
    }

    public function testLatestBackupIsServedAndCodeSnapshotsAreIgnored(): void
    {
        $this->put('backup_20261224_030000_000000.zip', 'old');
        $this->put('backup_20261225_030000_000000.zip', 'newest-content');
        // Plus récent par le nom, mais ce n'est pas une sauvegarde de données.
        $this->put('code_update_20261226_030000_000000.zip', 'code-snapshot');

        $response = $this->job()->run($this->request());

        $this->assertSame(200, $response->status());
        $headers = $response->headers();
        $this->assertSame('application/zip', $headers['Content-Type']);
        $this->assertSame('"backup_20261225_030000_000000.zip-14"', $headers['ETag']);
        $this->assertSame('no-store', $headers['Cache-Control']);
        $this->assertSame('backup_20261225_030000_000000.zip', $headers['X-Kintai-Backup']);
        $this->assertStringContainsString('backup_20261225_030000_000000.zip', $headers['Content-Disposition']);
        $this->assertSame('14', $headers['Content-Length']);
    }

    public function testMatchingIfNoneMatchGives304WithEtag(): void
    {
        $this->put('backup_20261225_030000_000000.zip', 'newest-content');

        $response = $this->job()->run($this->request('"backup_20261225_030000_000000.zip-14"'));

        $this->assertSame(304, $response->status());
        $this->assertSame('', $response->body());
        $this->assertSame('"backup_20261225_030000_000000.zip-14"', $response->headers()['ETag']);
        $this->assertArrayNotHasKey('Content-Disposition', $response->headers());
    }

    public function testAnotherEtagGivesTheFullFile(): void
    {
        $this->put('backup_20261225_030000_000000.zip', 'newest-content');

        $response = $this->job()->run($this->request('"backup_20261224_030000_000000.zip-14"'));

        $this->assertSame(200, $response->status());
    }

    public function testFetchDateIsRecordedOnlyOnceTheFileIsSent(): void
    {
        $this->put('backup_20261225_030000_000000.zip', 'newest-content');

        $response = $this->job()->run($this->request());
        $this->assertSame([], $this->saved, "rien avant l'envoi : un téléchargement coupé ne compte pas");

        ob_start();
        $response->send();
        $this->assertSame('newest-content', ob_get_clean());
        $this->assertCount(1, $this->saved);
    }

    public function testFetchDateIsRecordedOn200And304(): void
    {
        $this->put('backup_20261225_030000_000000.zip', 'newest-content');

        ob_start();
        $this->job()->run($this->request())->send();
        ob_end_clean();
        $this->job()->run($this->request('"backup_20261225_030000_000000.zip-14"'));

        $this->assertCount(2, $this->saved);
        foreach ($this->saved as $values) {
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                $values[SystemNotificationService::BACKUP_FETCHED_KEY],
            );
        }
    }
}
