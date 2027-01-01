<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\InstalledBundleManifestStore;
use PHPUnit\Framework\TestCase;

/**
 * Une erreur fatale PHP (classe d'entrée qui oublie une méthode abstraite du contrat) ne se rattrape pas : le test
 * lance de vrais processus PHP, voir tests/Fixtures/bundle-quarantine-run.php.
 */
final class BundleQuarantineProcessTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kintai_quarantine_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir($path . '/' . $name) ? $this->removeTree($path . '/' . $name) : unlink($path . '/' . $name);
        }
        rmdir($path);
    }

    /** Installe la version $version du module « quar-mod », sans la méthode register() si $broken, et l'active. */
    private function install(string $version, bool $broken): void
    {
        $root = $this->dir . '/quar-mod/' . $version;
        mkdir($root . '/src', 0775, true);
        file_put_contents($root . '/bundle.json', json_encode([
            'slug' => 'quar-mod', 'name' => 'Module de test', 'version' => $version,
            'namespace' => 'Quar\\Mod', 'entry_class' => 'Quar\\Mod\\ModBundle', 'kintai_contract' => '^1.0',
        ]));
        $register = $broken ? '' : "public function register(): void {}\n";
        file_put_contents(
            $root . '/src/ModBundle.php',
            "<?php\nnamespace Quar\\Mod;\nfinal class ModBundle extends \\kintai\\Core\\BundleContract\\Bundle\n{\n"
            . "public function getName(): string { return 'quar-mod'; }\n{$register}}\n",
        );
        (new InstalledBundleManifestStore($this->dir . '/installed.json'))->setActiveVersion('quar-mod', $version);
    }

    /** @return array{int, string, string} Code de sortie, sortie standard et sortie d'erreur. */
    private function runScript(): array
    {
        $script = dirname(__DIR__, 2) . '/Fixtures/bundle-quarantine-run.php';
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', $script, $this->dir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string, mixed> */
    private function quarantine(): array
    {
        $file = $this->dir . '/quarantine.json';
        return is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
    }

    public function testAFatalErrorWhileLoadingQuarantinesTheBundleForItsVersion(): void
    {
        $this->install('1.0.0', broken: true);

        [$code, $stdout, $stderr] = $this->runScript();

        $this->assertNotSame(0, $code);
        $entry = $this->quarantine()['quar-mod'] ?? null;
        $this->assertNotNull($entry, $stdout . $stderr);
        $this->assertSame('1.0.0', $entry['version']);
        $this->assertStringContainsString('contains 1 abstract method', $entry['error']);
        $this->assertStringContainsString('ModBundle.php', $entry['error']);
    }

    public function testAQuarantinedBundleIsListedWithoutLoadingItsClass(): void
    {
        $this->install('1.0.0', broken: true);
        $this->runScript();

        [$code, $stdout, $stderr] = $this->runScript();

        $this->assertSame(0, $code, $stdout . $stderr);
        $result = json_decode($stdout, true);
        $this->assertFalse($result['loaded']);
        $this->assertFalse($result['active']);
        $meta = $result['found']['quar-mod'];
        $this->assertSame('Module de test', $meta['label']);
        $this->assertNull($meta['incompatible']);
        $this->assertStringContainsString('contains 1 abstract method', $meta['load_error']);
        $this->assertStringContainsString('1.0.0', $meta['load_error']);
    }

    public function testChangingTheActiveVersionLiftsTheQuarantine(): void
    {
        $this->install('1.0.0', broken: true);
        $this->runScript();
        $this->install('1.0.1', broken: false);

        [$code, $stdout, $stderr] = $this->runScript();

        $this->assertSame(0, $code, $stdout . $stderr);
        $result = json_decode($stdout, true);
        $this->assertTrue($result['loaded']);
        $this->assertTrue($result['active']);
        $this->assertArrayNotHasKey('load_error', $result['found']['quar-mod']);
    }
}
