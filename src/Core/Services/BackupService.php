<?php

declare(strict_types=1);

namespace kintai\Core\Services;

use kintai\Core\Database\ReadMemo;
use Illuminate\Database\Capsule\Manager as Capsule;

final class BackupService
{
    private string $backupDir;
    private string $dbPath;
    private string $uploadsBase;
    private ?Capsule $capsule;

    public function __construct(?Capsule $capsule = null)
    {
        $this->backupDir = storage_path('backups');
        $this->dbPath = storage_path('app/database.sqlite');
        $this->uploadsBase = storage_path('uploads');
        $this->capsule = $capsule;
    }

    /**
     * Sauvegarde complète (base et fichiers envoyés). Lève une exception si l'archive est incomplète : une sauvegarde
     * annoncée comme réussie doit pouvoir être restaurée.
     */
    public function create(?string $note = null): array
    {
        $this->ensureBackupDir();

        // Précision microseconde : deux sauvegardes créées dans la même
        // seconde (clic manuel rapide, tests) ne doivent pas s'écraser.
        $timestamp = (new \DateTimeImmutable())->format('Ymd_His_u');
        $filename = "backup_{$timestamp}.zip";
        $filepath = $this->backupDir . '/' . $filename;
        $driver = $this->getDriver();
        $metadata = [
            'created_at' => date('Y-m-d H:i:s'),
            'note'       => $note ?? '',
            'driver'     => $driver,
        ];
        // La copie de la base doit exister jusqu'à la fermeture de l'archive : c'est là que les fichiers sont lus.
        $snapshot = $this->backupDir . '/.snapshot_' . bin2hex(random_bytes(4)) . '.sqlite';

        $zip = $this->openArchive($filepath);
        try {
            if ($driver === 'mysql') {
                $entry = 'database.sql';
                $zip->addFromString($entry, $this->dumpMysql());
            } else {
                $entry = 'database.sqlite';
                SqliteSnapshot::export($this->sqlitePdo(), $snapshot);
                $this->addFile($zip, $snapshot, $entry);
            }
            $zip->addFromString('backup.json', json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            if (is_dir($this->uploadsBase)) {
                $this->zipDir($zip, $this->uploadsBase, 'uploads');
            }

            $this->closeArchive($zip, $filepath, [$entry, 'backup.json']);
        } catch (\Throwable $e) {
            $this->discardArchive($zip, $filepath);
            throw $e;
        } finally {
            if (is_file($snapshot)) {
                unlink($snapshot);
            }
        }

        return [
            'filename'   => $filename,
            'filepath'   => $filepath,
            'size'       => filesize($filepath),
            'created_at' => $metadata['created_at'],
            'note'       => $note ?? '',
        ];
    }

    /** Chemin de la sauvegarde `backup_*.zip` la plus récente (les `code_*.zip` sont ignorés), ou null s'il n'y en a aucune. */
    public function latest(): ?string
    {
        $files = glob($this->backupDir . '/backup_*.zip');
        if ($files === false || $files === []) {
            return null;
        }
        rsort($files);
        return $files[0];
    }

    public function enforceRetention(int $maxKeep): int
    {
        if ($maxKeep <= 0) {
            return 0;
        }
        $files = glob($this->backupDir . '/backup_*.zip');
        if ($files === false || count($files) <= $maxKeep) {
            return 0;
        }
        rsort($files);
        $toDelete = array_slice($files, $maxKeep);
        $deleted = 0;
        foreach ($toDelete as $filepath) {
            if (unlink($filepath)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * Restaure une sauvegarde. Tout est vérifié avant de toucher aux données, puis l'état actuel est sauvegardé : si la
     * suite échoue, il est remis en place.
     */
    public function restore(string $filename): bool
    {
        // La restauration écrit directement sur le PDO : rien de lu avant ne doit resservir.
        ReadMemo::stop();
        $filepath = $this->getPath($filename);
        if (!file_exists($filepath)) {
            throw new \RuntimeException("Le fichier de backup '$filename' n'existe pas.");
        }

        $tmpDir = $this->backupDir . '/.restore_' . bin2hex(random_bytes(4));
        try {
            $this->extract($filepath, $tmpDir);
            $driver   = $this->getDriver();
            $database = $tmpDir . ($driver === 'mysql' ? '/database.sql' : '/database.sqlite');
            $this->assertRestorable($tmpDir, $driver, $database);

            $before = $this->create('[auto] Backup pré-restauration — ' . $filename);

            $mysqlTouched = false;
            try {
                if (is_dir($tmpDir . '/uploads')) {
                    $this->recurseCopy($tmpDir . '/uploads', $this->uploadsBase);
                }
                if ($driver === 'mysql') {
                    $mysqlTouched = true;
                    $this->restoreMysql($database);
                } else {
                    SqliteSnapshot::import($this->sqlitePdo(), $database);
                }
            } catch (\Throwable $e) {
                try {
                    $this->rollBack($before, $tmpDir . '/before', $mysqlTouched);
                } catch (\Throwable) {
                    throw new \RuntimeException(__('backup_error_rollback_failed', ['file' => $before['filename'], 'reason' => $e->getMessage()]), 0, $e);
                }
                throw new \RuntimeException(__('backup_error_restore_rolled_back', ['reason' => $e->getMessage()]), 0, $e);
            }
        } finally {
            $this->recurseRemove($tmpDir);
        }

        return true;
    }

    public function list(): array
    {
        $this->ensureBackupDir();

        $backups = [];
        $files = glob($this->backupDir . '/backup_*.zip');
        if ($files === false || $files === []) {
            return $backups;
        }

        rsort($files);

        foreach ($files as $filepath) {
            $filename = basename($filepath);
            $size = filesize($filepath);
            $mtime = filemtime($filepath);

            $note = '';
            $zip = new \ZipArchive();
            if ($zip->open($filepath) === true) {
                $meta = $zip->getFromName('backup.json');
                if ($meta !== false) {
                    $decoded = json_decode($meta, true);
                    if ($decoded && isset($decoded['created_at'])) {
                        $note = $decoded['note'] ?? '';
                        $mtime = strtotime($decoded['created_at']) ?: $mtime;
                    }
                }
                $zip->close();
            }

            $backups[] = [
                'filename'   => $filename,
                'size'       => $size,
                'created_at' => date('Y-m-d H:i:s', $mtime),
                'note'       => $note,
            ];
        }

        return $backups;
    }

    public function delete(string $filename): bool
    {
        $filepath = $this->getPath($filename);
        if (!file_exists($filepath)) {
            return false;
        }
        return unlink($filepath);
    }

    public function deleteAll(): int
    {
        $this->ensureBackupDir();
        $count = 0;
        foreach (glob($this->backupDir . '/backup_*.zip') ?: [] as $filepath) {
            if (unlink($filepath)) {
                $count++;
            }
        }
        return $count;
    }

    public function getPath(string $filename): string
    {
        return $this->backupDir . '/' . basename($filename);
    }

    /**
     * Zippe l'arborescence de l'application (hors storage/, vendor/ et .git/)
     * comme filet de sécurité manuel avant une mise à jour automatique.
     * vendor/ est exclu du snapshot : composer.lock y est inclus et permet
     * de le reconstruire.
     */
    public function createCodeSnapshot(string $label, ?string $basePath = null): string
    {
        $this->ensureBackupDir();

        $basePath ??= defined('BASE_PATH') ? BASE_PATH : dirname($this->backupDir, 2);
        $timestamp = (new \DateTimeImmutable())->format('Ymd_His_u');
        $safeLabel = preg_replace('/[^a-zA-Z0-9_-]/', '_', $label);
        $filename = "code_{$safeLabel}_{$timestamp}.zip";
        $filepath = $this->backupDir . '/' . $filename;

        $zip = $this->openArchive($filepath);

        $excluded = ['storage', 'vendor', '.git'];
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
            function (\SplFileInfo $current) use ($basePath, $excluded) {
                if (!$current->isDir()) {
                    return true;
                }
                $relative = str_replace('\\', '/', substr($current->getPathname(), strlen($basePath) + 1));
                return !in_array($relative, $excluded, true);
            }
        );
        $iterator = new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::SELF_FIRST);
        try {
            foreach ($iterator as $item) {
                $relative = str_replace('\\', '/', $iterator->getSubPathname());
                if ($item->isDir()) {
                    $zip->addEmptyDir($relative);
                } else {
                    $this->addFile($zip, $item->getPathname(), $relative);
                }
            }
            $this->closeArchive($zip, $filepath, []);
        } catch (\Throwable $e) {
            $this->discardArchive($zip, $filepath);
            throw $e;
        }

        return $filepath;
    }

    private function openArchive(string $filepath): \ZipArchive
    {
        $zip = new \ZipArchive();
        $res = $zip->open($filepath, \ZipArchive::CREATE);
        if ($res !== true) {
            throw new \RuntimeException(__('backup_error_archive_not_written', ['reason' => 'code ' . $res]));
        }
        return $zip;
    }

    private function addFile(\ZipArchive $zip, string $path, string $entry): void
    {
        if (!is_readable($path) || !$zip->addFile($path, $entry)) {
            throw new \RuntimeException(__('backup_error_file_unreadable', ['file' => $entry]));
        }
    }

    /**
     * Ferme l'archive et la relit. C'est à la fermeture que ZipArchive lit les fichiers et écrit sur le disque : disque
     * plein ou fichier verrouillé n'apparaissent que là, par un simple « false ». Une archive incomplète est supprimée.
     *
     * @param list<string> $required entrées sans lesquelles l'archive ne sert à rien
     */
    private function closeArchive(\ZipArchive $zip, string $filepath, array $required): void
    {
        error_clear_last();
        $reason = @$zip->close() ? null : (error_get_last()['message'] ?? 'ZipArchive::close()');

        if ($reason === null) {
            $written = new \ZipArchive();
            if (!is_file($filepath) || $written->open($filepath, \ZipArchive::CHECKCONS) !== true) {
                $reason = 'CHECKCONS';
            } else {
                foreach ($required as $entry) {
                    if ($written->locateName($entry) === false) {
                        $reason = $entry;
                    }
                }
                $written->close();
            }
        }
        if ($reason !== null) {
            $this->discardArchive($zip, $filepath);
            throw new \RuntimeException(__('backup_error_archive_not_written', ['reason' => $reason]));
        }
    }

    /**
     * Abandonne une archive inachevée. Sans cela, PHP l'écrit quand même à la destruction de l'objet, et une sauvegarde
     * incomplète apparaît dans la liste comme les autres.
     */
    private function discardArchive(\ZipArchive $zip, string $filepath): void
    {
        try {
            $zip->unchangeAll();
            @$zip->close();
        } catch (\ValueError) {
            // Archive déjà fermée.
        }
        if (is_file($filepath)) {
            @unlink($filepath);
        }
    }

    private function extract(string $filepath, string $target): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($filepath) !== true) {
            throw new \RuntimeException(__('backup_error_archive_unreadable'));
        }
        mkdir($target, 0755, true);
        $extracted = @$zip->extractTo($target);
        $zip->close();
        if (!$extracted) {
            throw new \RuntimeException(__('backup_error_archive_unreadable'));
        }
    }

    /** L'archive contient-elle une base lisible, du même type que celle de l'instance ? */
    private function assertRestorable(string $dir, string $driver, string $database): void
    {
        $archived = $this->readBackupMeta($dir)['driver'] ?? $driver;
        if ($archived !== $driver) {
            throw new \RuntimeException(__('backup_error_other_driver', ['archived' => (string) $archived, 'current' => $driver]));
        }
        if (!is_file($database) || filesize($database) === 0) {
            throw new \RuntimeException(__('backup_error_no_database'));
        }
        if ($driver === 'sqlite') {
            SqliteSnapshot::assertUsable($database);
        } elseif (!str_contains((string) file_get_contents($database), 'CREATE TABLE')) {
            throw new \RuntimeException(__('backup_error_database_damaged'));
        }
    }

    /** Base SQLite réellement utilisée par l'application ; à défaut de connexion, celle du dossier storage. */
    private function sqlitePdo(): \PDO
    {
        try {
            $conn = $this->conn();
        } catch (\Throwable) {
            if (!is_file($this->dbPath)) {
                throw new \RuntimeException(__('backup_error_database_unreadable'));
            }
            return new \PDO('sqlite:' . $this->dbPath, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        }
        // Hors du try : une base configurée mais illisible est une erreur, pas une raison d'en sauvegarder une autre.
        return $conn->getPdo();
    }

    private function readBackupMeta(string $dir): array
    {
        $path = $dir . '/backup.json';
        if (!file_exists($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function getDriver(): string
    {
        try {
            $conn = $this->capsule?->getConnection() ?? Capsule::connection();
            return $conn->getDriverName();
        } catch (\Throwable) {
            return 'sqlite';
        }
    }

    private function conn(): \Illuminate\Database\Connection
    {
        return $this->capsule?->getConnection() ?? Capsule::connection();
    }

    /**
     * Tables de l'application. Avec un préfixe, la base peut être partagée : celles des autres ne sont ni sauvegardées
     * ni remplacées.
     *
     * @return list<string>
     */
    private function getMysqlTableNames(): array
    {
        $conn = $this->conn();
        $rows = $conn->select('SHOW TABLES');
        $key = 'Tables_in_' . $conn->getConfig('database');
        $prefix = $conn->getTablePrefix();
        $tables = [];
        foreach ($rows as $row) {
            $rowArr = (array) $row;
            $table = (string) ($rowArr[$key] ?? reset($rowArr));
            if ($prefix === '' || str_starts_with($table, $prefix)) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    private function dumpMysql(): string
    {
        $conn = $this->conn();
        // Toutes les tables lues au même instant, même si d'autres requêtes écrivent pendant l'export.
        $conn->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $conn->getPdo()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            return $this->dumpMysqlTables($conn);
        } finally {
            $conn->getPdo()->exec('COMMIT');
        }
    }

    /** Lignes par INSERT : une seule requête par table dépassait max_allowed_packet à la restauration. */
    private const MYSQL_ROWS_PER_INSERT = 200;

    private function dumpMysqlTables(\Illuminate\Database\Connection $conn): string
    {
        $tables = $this->getMysqlTableNames();

        $sql = '';
        $sql .= "-- Kintai MySQL Dump\n";
        $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        foreach ($tables as $table) {
            $sql .= "DROP TABLE IF EXISTS `{$table}`;\n";
            $createSql = $conn->select("SHOW CREATE TABLE `{$table}`");
            $createRow = (array) $createSql[0];
            $createStmt = end($createRow);
            $sql .= $createStmt . ";\n\n";
            foreach (array_chunk($conn->select("SELECT * FROM `{$table}`"), self::MYSQL_ROWS_PER_INSERT) as $rows) {
                $values = [];
                foreach ($rows as $row) {
                    $vals = array_map(
                        static fn(mixed $val): string => $val === null ? 'NULL' : $conn->getPdo()->quote((string) $val),
                        (array) $row,
                    );
                    $values[] = '(' . implode(',', $vals) . ')';
                }
                $sql .= "INSERT INTO `{$table}` VALUES\n" . implode(",\n", $values) . ";\n\n";
            }
        }

        $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";
        return $sql;
    }

    /**
     * Remet les fichiers et la base dans l'état de la sauvegarde prise juste avant. La base SQLite n'en a pas besoin (sa
     * transaction s'est annulée) ; MySQL, lui, valide chaque DROP/CREATE aussitôt.
     *
     * @param array{filename: string, filepath: string} $before
     */
    private function rollBack(array $before, string $dir, bool $restoreDatabase): void
    {
        $this->extract($before['filepath'], $dir);
        if ($restoreDatabase) {
            $this->restoreMysql($dir . '/database.sql');
        }
        if (is_dir($dir . '/uploads')) {
            $this->recurseCopy($dir . '/uploads', $this->uploadsBase);
        }
    }

    private function restoreMysql(string $sqlFile): void
    {
        $pdo = $this->conn()->getPdo();
        $sql = (string) file_get_contents($sqlFile);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            // Toutes les tables, pas seulement celles de l'archive : une table créée depuis (mise à jour, module) ferait
            // échouer la migration qui la recrée.
            foreach ($this->getMysqlTableNames() as $table) {
                $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
            }
            foreach ($this->splitSqlStatements($sql) as $stmt) {
                $stmt = trim($stmt);
                if ($stmt !== '') {
                    $pdo->exec($stmt);
                }
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $inString = false;
        $stringChar = '';
        $escapeNext = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($escapeNext) {
                $current .= $ch;
                $escapeNext = false;
                continue;
            }
            if ($ch === '\\' && $inString) {
                $current .= $ch;
                $escapeNext = true;
                continue;
            }
            if ($inString) {
                $current .= $ch;
                if ($ch === $stringChar) {
                    $inString = false;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $current .= $ch;
                $inString = true;
                $stringChar = $ch;
                continue;
            }
            if ($ch === ';') {
                $statements[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $remaining = trim($current);
        if ($remaining !== '') {
            $statements[] = $remaining;
        }

        return $statements;
    }

    private function ensureBackupDir(): void
    {
        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0755, true);
        }
    }

    private function zipDir(\ZipArchive $zip, string $dir, string $zipPrefix): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $localPath = $zipPrefix . '/' . $iterator->getSubPathname();
            if ($item->isDir()) {
                $zip->addEmptyDir($localPath);
            } else {
                $this->addFile($zip, $item->getPathname(), $localPath);
            }
        }
    }

    private function recurseCopy(string $src, string $dst): void
    {
        if (!is_dir($dst)) {
            mkdir($dst, 0755, true);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $target = $dst . '/' . $iterator->getSubPathname();
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0755, true);
                }
            } else {
                if (!@copy($item->getPathname(), $target)) {
                    throw new \RuntimeException(__('backup_error_file_not_restored', ['file' => $iterator->getSubPathname()]));
                }
            }
        }
    }

    private function recurseRemove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getRealPath());
            } else {
                unlink($item->getRealPath());
            }
        }
        rmdir($dir);
    }
}
