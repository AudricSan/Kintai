<?php

declare(strict_types=1);

namespace kintai\Core\Services;

/**
 * Copie et remise en place d'une base SQLite en service. Copier le fichier tel quel pouvait saisir une écriture à moitié
 * faite, et l'écraser pouvait laisser une base illisible si la copie s'interrompait : tout passe ici par SQLite.
 */
final class SqliteSnapshot
{
    /** Écrit dans $target une copie cohérente de la base, même si d'autres requêtes y écrivent. */
    public static function export(\PDO $pdo, string $target): void
    {
        if (version_compare((string) $pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.27.0', '>=')) {
            $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
        } else {
            self::copyLocked($pdo, $target);
        }
        if (!is_file($target)) {
            throw new \RuntimeException(__('backup_error_database_unreadable'));
        }
    }

    /** SQLite d'avant 3.27 (encore chez certains hébergeurs) n'a pas VACUUM INTO : copie du fichier, écritures bloquées. */
    private static function copyLocked(\PDO $pdo, string $target): void
    {
        $source = (string) $pdo->query('PRAGMA database_list')->fetch(\PDO::FETCH_ASSOC)['file'];
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($source === '' || !@copy($source, $target)) {
                throw new \RuntimeException(__('backup_error_database_unreadable'));
            }
        } finally {
            $pdo->exec('COMMIT');
        }
    }

    /** Refuse un fichier qui n'est pas une base SQLite saine et non vide. */
    public static function assertUsable(string $path): void
    {
        try {
            $pdo    = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $sound  = $pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
            $tables = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn();
        } catch (\PDOException) {
            $sound = false;
        }
        if (!$sound || $tables === 0) {
            throw new \RuntimeException(__('backup_error_database_damaged'));
        }
    }

    /**
     * Remplace tout le contenu de la base par celui de $source, en une seule transaction exclusive : les autres requêtes
     * attendent, et en cas d'erreur ou de coupure SQLite garde la base d'avant.
     */
    public static function import(\PDO $pdo, string $source): void
    {
        $foreignKeys = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn();
        // Sans effet dans une transaction : à régler avant.
        $pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $pdo->exec('ATTACH DATABASE ' . $pdo->quote($source) . ' AS restored');
            try {
                self::replaceContent($pdo);
            } finally {
                // Même en échec : sinon le fichier reste ouvert et ne peut pas être supprimé sous Windows.
                $pdo->exec('DETACH DATABASE restored');
            }
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ' . $foreignKeys);
        }
    }

    private static function replaceContent(\PDO $pdo): void
    {
        $pdo->exec('BEGIN EXCLUSIVE');
        try {
            self::dropAll($pdo);
            self::copyAll($pdo);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // SQLite a déjà annulé de lui-même (disque plein) : l'erreur utile est la première.
            }
            throw $e;
        }
    }

    private static function dropAll(\PDO $pdo): void
    {
        $objects = self::objects($pdo, 'main');
        foreach (['trigger', 'view', 'table'] as $type) {
            foreach ($objects as $object) {
                if ($object['type'] === $type) {
                    $pdo->exec('DROP ' . strtoupper($type) . ' main.' . self::identifier($object['name']));
                }
            }
        }
    }

    private static function copyAll(\PDO $pdo): void
    {
        $objects = self::objects($pdo, 'restored');
        // Données avant index, vues et déclencheurs : plus rapide, et aucun déclencheur ne s'exécute pendant la copie.
        foreach (['table', 'index', 'view', 'trigger'] as $type) {
            foreach ($objects as $object) {
                if ($object['type'] !== $type) {
                    continue;
                }
                $pdo->exec($object['sql']);
                if ($type === 'table') {
                    $table = self::identifier($object['name']);
                    // table_info omet les colonnes calculées, que SQLite refuse de recevoir.
                    $columns = implode(', ', array_map(
                        self::identifier(...),
                        array_column($pdo->query("PRAGMA restored.table_info($table)")->fetchAll(\PDO::FETCH_ASSOC), 'name'),
                    ));
                    $pdo->exec("INSERT INTO main.$table ($columns) SELECT $columns FROM restored.$table");
                }
            }
        }
        // Compteurs AUTOINCREMENT : sans eux, un identifiant supprimé pourrait être réattribué.
        $hasSequence = static fn(string $schema): bool
            => (bool) $pdo->query("SELECT COUNT(*) FROM $schema.sqlite_master WHERE name = 'sqlite_sequence'")->fetchColumn();
        if ($hasSequence('main') && $hasSequence('restored')) {
            $pdo->exec('DELETE FROM main.sqlite_sequence');
            $pdo->exec('INSERT INTO main.sqlite_sequence SELECT * FROM restored.sqlite_sequence');
        }
    }

    /** @return list<array{type: string, name: string, sql: string}> objets créés par l'application, sans ceux de SQLite */
    private static function objects(\PDO $pdo, string $schema): array
    {
        return $pdo->query(
            "SELECT type, name, sql FROM $schema.sqlite_master WHERE sql IS NOT NULL AND substr(name, 1, 7) <> 'sqlite_' ORDER BY rowid"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private static function identifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
