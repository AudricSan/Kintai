<?php

declare(strict_types=1);

/**
 * Sauvegarde puis restauration sur un vrai MySQL : les tests unitaires ne couvrent que SQLite. Travaille dans sa propre
 * base, créée puis supprimée. Appelé par mysql-smoke-test.sh.
 *
 * Variables : MYSQL_HOST, MYSQL_PORT, MYSQL_USER, MYSQL_PASSWORD.
 */

use Illuminate\Database\Capsule\Manager as Capsule;
use kintai\Core\Services\BackupService;

if (getenv('CI') !== 'true') {
    fwrite(STDERR, "Refus : à lancer en CI (CI=true), jamais sur une installation réelle.\n");
    exit(2);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$database = 'kintai_backup_roundtrip';
$storage  = sys_get_temp_dir() . '/kintai_roundtrip_' . bin2hex(random_bytes(4));
mkdir($storage . '/backups', 0775, true);
putenv('KINTAI_STORAGE_PATH=' . $storage);

$config = [
    'driver' => 'mysql', 'host' => getenv('MYSQL_HOST') ?: '127.0.0.1', 'port' => getenv('MYSQL_PORT') ?: 3306,
    'username' => getenv('MYSQL_USER') ?: 'root', 'password' => getenv('MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => 'kt_',
];
$server = new PDO("mysql:host={$config['host']};port={$config['port']}", $config['username'], $config['password']);
$server->exec("DROP DATABASE IF EXISTS `$database`");
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");

$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('ÉCHEC : ' . $label);
    }
};

$status = 0;
try {
    $capsule = new Capsule();
    $capsule->addConnection($config + ['database' => $database]);
    $db = $capsule->getConnection();
    $db->unprepared('CREATE TABLE kt_stores (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100))');
    $db->unprepared('CREATE TABLE kt_users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100), note TEXT NULL, store_id INT,
        FOREIGN KEY (store_id) REFERENCES kt_stores(id) ON DELETE CASCADE)');
    $db->table('stores')->insert(['name' => '東京']);
    $tricky = "L'été ; \"guillemets\" \\ fin\n-- pas un commentaire";
    // Plus d'un lot d'INSERT.
    for ($i = 0; $i < 450; $i++) {
        $db->table('users')->insert(['name' => 'u' . $i, 'note' => $i % 2 === 0 ? $tricky : null, 'store_id' => 1]);
    }
    $before  = $db->table('users')->orderBy('id')->get()->toJson();
    $service = new BackupService($capsule);
    $backup  = $service->create();

    $db->table('users')->delete();
    $db->table('stores')->update(['name' => 'changé']);
    $db->unprepared('CREATE TABLE kt_added_later (id INT)');
    // Table d'une autre application, dans la même base : la restauration ne doit pas y toucher.
    $db->unprepared('CREATE TABLE autre_appli (id INT)');
    $service->restore($backup['filename']);
    $check($db->table('users')->orderBy('id')->get()->toJson() === $before, 'employés différents après restauration');
    $check($db->table('stores')->value('name') === '東京', 'magasin différent après restauration');
    $check($db->select("SHOW TABLES LIKE 'autre_appli'") !== [], "table d'une autre application supprimée");
    $check(!$db->getSchemaBuilder()->hasTable('added_later'), 'table créée après la sauvegarde encore présente');

    // Une restauration qui échoue en route : la première table est déjà supprimée quand l'erreur survient.
    $zip = new ZipArchive();
    $zip->open($storage . '/backups/backup_broken.zip', ZipArchive::CREATE);
    $zip->addFromString('backup.json', '{"driver":"mysql"}');
    $zip->addFromString('database.sql', "SET FOREIGN_KEY_CHECKS = 0;\nDROP TABLE kt_users;\nCREATE TABLE kt_intruse (id INT);\nCREATE TABLE erreur (;\n");
    $zip->close();
    try {
        $service->restore('backup_broken.zip');
        $failed = false;
    } catch (RuntimeException) {
        $failed = true;
    }
    $check($failed, 'une restauration en erreur doit être signalée');
    $check($db->table('users')->orderBy('id')->get()->toJson() === $before, 'employés perdus après une restauration en erreur');
    $check(!$db->getSchemaBuilder()->hasTable('intruse'), 'table de l\'archive fautive encore présente');
    $check((int) $db->selectOne('SELECT @@foreign_key_checks AS f')->f === 1, 'clés étrangères restées désactivées');

    echo "OK : sauvegarde, restauration et retour en arrière sur MySQL.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $status = 1;
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
    array_map('unlink', glob($storage . '/backups/*') ?: []);
    rmdir($storage . '/backups');
    rmdir($storage);
}
exit($status);
