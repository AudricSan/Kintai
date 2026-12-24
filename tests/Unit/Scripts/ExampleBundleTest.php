<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Scripts;

use PHPUnit\Framework\TestCase;

/** Le module d'exemple cité par la documentation doit toujours fonctionner avec le code courant : on lance ses propres tests. */
final class ExampleBundleTest extends TestCase
{
    public function testTheExampleBundlePassesItsOwnTests(): void
    {
        $root = dirname(__DIR__, 3);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/vendor/phpunit/phpunit/phpunit') . ' --configuration '
            . escapeshellarg($root . '/examples/kintai-bundle-coffee-fund/phpunit.xml') . ' 2>&1', $output, $code);

        $this->assertSame(0, $code, implode("\n", $output));
    }

    public function testDevBundleRefusesAFolderThatIsNotABundle(): void
    {
        $script = dirname(__DIR__, 3) . '/scripts/dev-bundle.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg(sys_get_temp_dir()) . ' 2>&1', $output, $code);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No bundle.json', implode("\n", $output));
    }
}
