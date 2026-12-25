<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\Services\DataMaintenanceLock;
use PHPUnit\Framework\TestCase;

/**
 * scripts/cron.php refuse de lancer une tâche pendant une restauration ou une réinitialisation. Seul appelant de
 * CronRunner::runLocal(), le script est testé tel quel, dans un vrai processus PHP.
 */
final class CronScriptMaintenanceLockTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/kintai_cronlock_test_' . bin2hex(random_bytes(4));
        mkdir($this->storage, 0775, true);
        file_put_contents($this->storage . '/installed.lock', 'x');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storage . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->storage);
    }

    /** @return array{int, string} Code de sortie et sortie d'erreur. */
    private function runCron(): array
    {
        $script = dirname(__DIR__, 3) . '/scripts/cron.php';
        $process = proc_open(
            [PHP_BINARY, $script, 'backup'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['KINTAI_STORAGE_PATH' => $this->storage]),
        );
        $this->assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stderr];
    }

    public function testCronRefusesToRunWhileTheMaintenanceLockIsHeld(): void
    {
        (new DataMaintenanceLock($this->storage . '/data-maintenance.lock'))->acquire('restore');

        [$code, $stderr] = $this->runCron();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Maintenance en cours', $stderr);
    }
}
