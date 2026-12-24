<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use kintai\Core\Services\BackupService;
use kintai\Core\Services\SqliteSnapshot;
use PHPUnit\Framework\TestCase;

/** Une sauvegarde incomplète est une erreur, et une restauration qui échoue laisse les données en place. */
final class BackupReliabilityTest extends TestCase
{
    private string $dir;
    private Capsule $capsule;
    private BackupService $service;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kintai_backup_rel_' . bin2hex(random_bytes(4));
        foreach (['backups', 'app', 'uploads'] as $sub) {
            mkdir($this->dir . '/' . $sub, 0775, true);
        }
        putenv('KINTAI_STORAGE_PATH=' . $this->dir);
        $this->capsule = $this->connect($this->dir . '/app/database.sqlite');
        $this->capsule->getConnection()->unprepared(
            'CREATE TABLE stores (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT);
             CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, store_id INTEGER REFERENCES stores(id) ON DELETE CASCADE);
             CREATE TABLE totals (a INTEGER, twice INTEGER GENERATED ALWAYS AS (a * 2) STORED);
             INSERT INTO totals (a) VALUES (4);
             CREATE UNIQUE INDEX users_name ON users(name);
             INSERT INTO stores (name) VALUES (\'東京\');
             INSERT INTO users (name, store_id) VALUES (\'Alice\', 1);'
        );
        file_put_contents($this->dir . '/uploads/photo.txt', 'avant');
        $this->service = new BackupService($this->capsule);
    }

    protected function tearDown(): void
    {
        $this->capsule->getConnection()->disconnect();
        unset($this->capsule, $this->service);
        gc_collect_cycles();
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
        putenv('KINTAI_STORAGE_PATH');
    }

    private function connect(string $path): Capsule
    {
        touch($path);
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
        return $capsule;
    }

    /** @return list<string> */
    private function names(): array
    {
        return $this->capsule->getConnection()->table('users')->orderBy('id')->pluck('name')->all();
    }

    /** @param array<string, string> $files */
    private function archive(string $filename, array $files): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->dir . '/backups/' . $filename, \ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    private function assertRestoreRefused(string $filename): void
    {
        try {
            $this->service->restore($filename);
            $this->fail('La restauration aurait dû être refusée.');
        } catch (\RuntimeException) {
            $this->assertSame(['Alice'], $this->names());
            $this->assertSame('avant', file_get_contents($this->dir . '/uploads/photo.txt'));
            $this->assertSame([], glob($this->dir . '/backups/.*_*'), 'fichiers temporaires laissés');
        }
    }

    public function testAnArchiveThatCannotBeWrittenIsAnError(): void
    {
        // Le dossier disparaît entre l'ouverture et la fermeture de l'archive : même chemin de code qu'un disque plein.
        $zip = new \ZipArchive();
        mkdir($this->dir . '/gone');
        $path = $this->dir . '/gone/backup_x.zip';
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('a', 'a');
        rmdir($this->dir . '/gone');

        $this->expectException(\RuntimeException::class);
        (new \ReflectionMethod(BackupService::class, 'closeArchive'))->invoke($this->service, $zip, $path, []);
    }

    public function testAnArchiveMissingAnEntryIsAnErrorAndIsRemoved(): void
    {
        $zip  = new \ZipArchive();
        $path = $this->dir . '/backups/backup_x.zip';
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('backup.json', '{}');

        try {
            (new \ReflectionMethod(BackupService::class, 'closeArchive'))->invoke($this->service, $zip, $path, ['database.sqlite']);
            $this->fail('Une archive sans base aurait dû être refusée.');
        } catch (\RuntimeException) {
            $this->assertFileDoesNotExist($path);
        }
    }

    public function testAnUnfinishedArchiveIsNeverWritten(): void
    {
        $zip  = new \ZipArchive();
        $path = $this->dir . '/backups/backup_x.zip';
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('database.sqlite', 'début');

        (new \ReflectionMethod(BackupService::class, 'discardArchive'))->invoke($this->service, $zip, $path);
        unset($zip);
        gc_collect_cycles();

        $this->assertFileDoesNotExist($path);
    }

    public function testTheCopyForOldSqliteVersionsIsUsable(): void
    {
        $target = $this->dir . '/copy.sqlite';
        (new \ReflectionMethod(SqliteSnapshot::class, 'copyLocked'))->invoke(null, $this->capsule->getConnection()->getPdo(), $target);

        SqliteSnapshot::assertUsable($target);
        $this->assertSame('Alice', (new \PDO('sqlite:' . $target))->query('SELECT name FROM users')->fetchColumn());
    }

    public function testRestoreBringsBackTheDatabaseAndTheFiles(): void
    {
        $backup = $this->service->create();
        $conn   = $this->capsule->getConnection();
        $conn->table('users')->insert(['name' => 'Bob', 'store_id' => 1]);
        $conn->table('stores')->where('id', 1)->update(['name' => 'changé']);
        $conn->unprepared('CREATE TABLE added_later (id INTEGER)');
        file_put_contents($this->dir . '/uploads/photo.txt', 'après');

        $this->service->restore($backup['filename']);

        $this->assertSame(['Alice'], $this->names());
        $this->assertSame('東京', $conn->table('stores')->value('name'));
        $this->assertFalse($conn->getSchemaBuilder()->hasTable('added_later'));
        $this->assertSame('avant', file_get_contents($this->dir . '/uploads/photo.txt'));
        $this->assertSame(8, (int) $conn->table('totals')->value('twice'));
        // Index, compteur AUTOINCREMENT et clés étrangères sont conservés.
        $this->assertSame('users_name', $conn->selectOne("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'users_name'")->name);
        $this->assertSame(2, $conn->table('users')->insertGetId(['name' => 'Chloé', 'store_id' => 1]));
        $this->assertSame(1, (int) $conn->selectOne('PRAGMA foreign_keys')->foreign_keys);
        // La sauvegarde automatique d'avant restauration contient l'état remplacé.
        $this->assertCount(2, $this->service->list());
    }

    public function testABackupIsConsistentWhileAnotherConnectionIsWriting(): void
    {
        $other = new \PDO('sqlite:' . $this->dir . '/app/database.sqlite');
        $other->beginTransaction();
        $other->exec("INSERT INTO users (name, store_id) VALUES ('En cours', 1)");
        $backup = $this->service->create();
        $other->rollBack();

        $zip = new \ZipArchive();
        $zip->open($backup['filepath']);
        file_put_contents($this->dir . '/copy.sqlite', $zip->getFromName('database.sqlite'));
        $zip->close();
        $copy = new \PDO('sqlite:' . $this->dir . '/copy.sqlite');
        $this->assertSame(['Alice'], $copy->query('SELECT name FROM users')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAnArchiveWithoutDatabaseIsRefused(): void
    {
        $this->archive('backup_a.zip', ['backup.json' => '{"driver":"sqlite"}', 'uploads/photo.txt' => 'archive']);
        $this->assertRestoreRefused('backup_a.zip');
    }

    public function testADamagedDatabaseIsRefused(): void
    {
        $this->archive('backup_b.zip', ['backup.json' => '{"driver":"sqlite"}', 'database.sqlite' => str_repeat('x', 5000), 'uploads/photo.txt' => 'archive']);
        $this->assertRestoreRefused('backup_b.zip');
    }

    public function testAnEmptyDatabaseIsRefused(): void
    {
        $this->archive('backup_c.zip', ['backup.json' => '{"driver":"sqlite"}', 'database.sqlite' => '', 'uploads/photo.txt' => 'archive']);
        $this->assertRestoreRefused('backup_c.zip');
    }

    /** La base passe les vérifications mais ne peut pas être importée : les fichiers déjà copiés sont remis. */
    public function testFilesArePutBackWhenTheDatabaseCannotBeImported(): void
    {
        $backup = $this->service->create();
        file_put_contents($this->dir . '/uploads/photo.txt', 'après');
        $conn = $this->capsule->getConnection();
        $conn->table('users')->update(['name' => 'Bob']);
        // Une autre connexion garde la base en écriture : la lire reste possible, la remplacer non.
        $conn->unprepared('PRAGMA busy_timeout = 0');
        $other = new \PDO('sqlite:' . $this->dir . '/app/database.sqlite');
        $other->exec('BEGIN IMMEDIATE');

        try {
            $this->service->restore($backup['filename']);
            $this->fail('La restauration aurait dû échouer.');
        } catch (\RuntimeException) {
            $other->exec('ROLLBACK');
            unset($other);
            $this->assertCount(2, $this->service->list(), "l'échec doit survenir après la sauvegarde préalable");
            $this->assertSame([], glob($this->dir . '/backups/.*_*'), 'copie de la base laissée sur le disque');
            $this->assertSame('après', file_get_contents($this->dir . '/uploads/photo.txt'));
            $this->assertSame(['Bob'], $this->names());
            $this->assertSame(1, (int) $conn->selectOne('PRAGMA foreign_keys')->foreign_keys);
        }
    }

    public function testABackupFromAnotherDatabaseTypeIsRefused(): void
    {
        $this->archive('backup_d.zip', ['backup.json' => '{"driver":"mysql"}', 'database.sql' => 'SELECT 1;', 'uploads/photo.txt' => 'archive']);
        $this->assertRestoreRefused('backup_d.zip');
    }

    public function testAnUnreadableArchiveIsRefused(): void
    {
        file_put_contents($this->dir . '/backups/backup_e.zip', 'pas un zip');
        $this->assertRestoreRefused('backup_e.zip');
    }
}
