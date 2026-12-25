<?php

declare(strict_types=1);

namespace kintai\Core\Database;

use Closure;
use Illuminate\Database\Connection;
use WeakMap;

/**
 * Mémoire de lecture des dépôts, le temps d'une requête web : la même ligne n'est lue qu'une fois en base.
 *
 * Toute écriture passée par la connexion la vide entièrement, d'où qu'elle vienne (dépôt, modèle, bundle), et une
 * transaction en cours n'y lit ni n'y écrit : une annulation ne peut donc pas y laisser une valeur périmée. Inactive
 * hors requête web (cron, scripts, tests), où un processus long verrait sinon des données dépassées.
 *
 * Une écriture faite directement sur le PDO lui échappe : appeler stop() avant (voir BackupService::restore()).
 */
final class ReadMemo
{
    /** Au-delà de ce nombre d'identifiants lus un par un, grouped() lit la table en une fois. */
    private const SINGLE_READS = 5;

    private static ?Connection $connection = null;

    /** @var WeakMap<Connection, true>|null connexions déjà surveillées */
    private static ?WeakMap $watched = null;

    /** @var array<string, mixed> */
    private static array $values = [];

    /** @var array<string, array<int, mixed>> */
    private static array $rows = [];

    /** @var array<string, array<int, mixed>> */
    private static array $tables = [];

    public static function start(Connection $connection): void
    {
        self::flush();
        self::$connection = $connection;
        self::$watched ??= new WeakMap();
        if (!isset(self::$watched[$connection])) {
            self::$watched[$connection] = true;
            $connection->beforeExecuting(static function (string $query): void {
                if (strncasecmp(ltrim($query), 'select', 6) !== 0) {
                    self::flush();
                }
            });
        }
    }

    public static function stop(): void
    {
        self::$connection = null;
        self::flush();
    }

    /**
     * @template T
     * @param Closure(): T $read
     * @return T
     */
    public static function remember(string $key, Closure $read): mixed
    {
        if (!self::isActive()) {
            return $read();
        }
        if (!array_key_exists($key, self::$values)) {
            self::$values[$key] = $read();
        }
        return self::$values[$key];
    }

    /**
     * Valeur rattachée à un identifiant. Les premières sont lues une par une ; quand une page en demande davantage
     * (liste du personnel, calendrier), $readAll charge toute la table. À réserver aux tables de taille modeste.
     *
     * @template T
     * @param Closure(): T              $readOne
     * @param Closure(): array<int, T>  $readAll valeurs indexées par identifiant
     * @param T                         $missing valeur d'un identifiant absent de $readAll
     * @return T
     */
    public static function grouped(string $key, int $id, Closure $readOne, Closure $readAll, mixed $missing): mixed
    {
        if (!self::isActive()) {
            return $readOne();
        }
        if (isset(self::$tables[$key])) {
            return self::$tables[$key][$id] ?? $missing;
        }
        $known = self::$rows[$key] ?? [];
        if (array_key_exists($id, $known)) {
            return $known[$id];
        }
        if (count($known) >= self::SINGLE_READS) {
            self::$tables[$key] = $readAll();
            return self::$tables[$key][$id] ?? $missing;
        }
        return self::$rows[$key][$id] = $readOne();
    }

    private static function isActive(): bool
    {
        return self::$connection !== null && self::$connection->transactionLevel() === 0;
    }

    private static function flush(): void
    {
        self::$values = self::$rows = self::$tables = [];
    }
}
