<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core\Cron;

use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use kintai\Core\Cron\BackupJob;
use kintai\Core\Repositories\AppSettingsRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Services\AppSettingsService;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\BackupService;
use kintai\Core\Services\SystemNotificationService;

final class BackupJobTest extends TestCase
{
    private BackupJob $job;
    private string $tmpDir;

    protected function setUp(): void
    {
        $logger = new AuditLogger();

        // Évite de passer par le vrai DatabaseAppSettingsRepository (Eloquent),
        // qui nécessite une connexion DB non disponible en test unitaire.
        $repo = $this->createStub(AppSettingsRepositoryInterface::class);
        $repo->method('all')->willReturn([]);
        $settings = new AppSettingsService($repo);

        // Tout le dossier storage est isolé, pas seulement les archives produites : sinon chaque test compresse la
        // vraie base et les vrais fichiers de la machine.
        $this->tmpDir = sys_get_temp_dir() . '/kintai_backupjob_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/backups', 0775, true);
        putenv('KINTAI_STORAGE_PATH=' . $this->tmpDir);
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->getConnection()->unprepared('CREATE TABLE users (id INTEGER PRIMARY KEY)');

        $this->job = new BackupJob($logger, $settings, new BackupService($capsule));
    }

    // -------------------------------------------------------------------------
    // getName()
    // -------------------------------------------------------------------------

    public function testGetNameReturnsBackup(): void
    {
        $this->assertSame('backup', $this->job->getName());
    }

    // -------------------------------------------------------------------------
    // run()
    // -------------------------------------------------------------------------

    public function testRunReturnsOkOnSuccess(): void
    {
        $response = $this->job->run($this->makeRequest());
        $data     = json_decode($response->body(), true);

        $this->assertSame(200, $response->status());
        $this->assertTrue($data['ok']);
        $this->assertStringContainsString('backup_', $data['filename']);
        $this->assertIsInt($data['size']);
    }

    public function testRunWithCustomNote(): void
    {
        $response = $this->job->run($this->makeRequest(['note' => 'Avant mise à jour']));
        $data     = json_decode($response->body(), true);

        $this->assertTrue($data['ok']);
    }

    /** Un échec est mémorisé pour alerter les Owners, quel que soit le type d'erreur. */
    public function testAFailedBackupIsReportedAndRemembered(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        // VACUUM est interdit dans une transaction : PDOException.
        $capsule->getConnection()->beginTransaction();
        $repo = $this->createMock(AppSettingsRepositoryInterface::class);
        $repo->method('all')->willReturn([]);
        $repo->expects($this->once())->method('setMany')->with($this->callback(
            static fn(array $values): bool => ($values[SystemNotificationService::BACKUP_FAILURE_KEY] ?? '') !== '',
        ));
        $job = new BackupJob(new AuditLogger(), new AppSettingsService($repo), new BackupService($capsule));

        $response = $job->run($this->makeRequest());

        $this->assertSame(500, $response->status());
        $this->assertSame([], glob($this->tmpDir . '/backups/*'));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeRequest(array $query = []): Request
    {
        $queryStr = $query ? '?' . http_build_query($query) : '';
        $_SERVER  = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => "/cron/backup$queryStr", 'SCRIPT_NAME' => '/index.php'];
        $_GET     = $query;
        $_POST    = $_COOKIE = $_FILES = [];
        return new Request();
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        $_GET    = [];
        $_POST   = [];

        putenv('KINTAI_STORAGE_PATH');

        foreach (glob($this->tmpDir . '/backups/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->tmpDir . '/backups');
        @unlink($this->tmpDir . '/backups');
        rmdir($this->tmpDir);
    }

    public function testOptionalBackupServiceDefaultsWhenOmitted(): void
    {
        // Le service de sauvegarde facultatif a une valeur par défaut : « ??= » sur une propriété en lecture seule levait une Error.
        $repo = $this->createStub(AppSettingsRepositoryInterface::class);
        $repo->method('all')->willReturn([]);
        $job = new BackupJob(new AuditLogger(), new AppSettingsService($repo));

        $this->assertSame('backup', $job->getName());
    }
}
