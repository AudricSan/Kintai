<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\BundleQuarantine;
use PHPUnit\Framework\TestCase;

final class BundleQuarantineTest extends TestCase
{
    private string $dir;
    private BundleQuarantine $quarantine;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kintai_quarantine_unit_' . bin2hex(random_bytes(4));
        $this->quarantine = new BundleQuarantine($this->dir . '/quarantine.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /** @return array{type: int, message: string, file: string, line: int} */
    private function fatal(string $message = 'Class X contains 1 abstract method', int $type = E_ERROR): array
    {
        return ['type' => $type, 'message' => $message, 'file' => '/tmp/XBundle.php', 'line' => 7];
    }

    public function testAFatalErrorWhileLoadingIsRecorded(): void
    {
        BundleQuarantine::track('mod', '1.2.3', fn() => $this->quarantine->handleShutdown($this->fatal()));

        $error = $this->quarantine->errorFor('mod', '1.2.3');
        $this->assertStringContainsString('contains 1 abstract method', (string) $error);
        $this->assertStringContainsString('XBundle.php:7', (string) $error);
    }

    public function testNothingIsRecordedWithoutALoadingMarker(): void
    {
        $this->quarantine->handleShutdown($this->fatal());

        $this->assertFileDoesNotExist($this->dir . '/quarantine.json');
    }

    public function testTheMarkerIsRemovedOnceTheStepIsDone(): void
    {
        BundleQuarantine::track('mod', '1.0.0', static fn() => null);
        try {
            BundleQuarantine::track('mod', '1.0.0', static fn() => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        $this->quarantine->handleShutdown($this->fatal());

        $this->assertFileDoesNotExist($this->dir . '/quarantine.json');
    }

    public function testNoMarkerWithoutAKnownVersion(): void
    {
        BundleQuarantine::track('legacy', null, fn() => $this->quarantine->handleShutdown($this->fatal()));

        $this->assertFileDoesNotExist($this->dir . '/quarantine.json');
    }

    public function testResourceExhaustionAndNonFatalErrorsAreIgnored(): void
    {
        BundleQuarantine::track('mod', '1.0.0', function (): void {
            $this->quarantine->handleShutdown($this->fatal('Allowed memory size of 1 bytes exhausted'));
            $this->quarantine->handleShutdown($this->fatal('Maximum execution time of 30 seconds exceeded'));
            $this->quarantine->handleShutdown($this->fatal('Undefined variable', E_WARNING));
            $this->quarantine->handleShutdown(null);
        });

        $this->assertFileDoesNotExist($this->dir . '/quarantine.json');
    }

    public function testEntriesOfOtherBundlesAreKept(): void
    {
        BundleQuarantine::track('one', '1.0.0', fn() => $this->quarantine->handleShutdown($this->fatal('first')));
        BundleQuarantine::track('two', '2.0.0', fn() => $this->quarantine->handleShutdown($this->fatal('second')));

        $this->assertStringContainsString('first', (string) $this->quarantine->errorFor('one', '1.0.0'));
        $this->assertStringContainsString('second', (string) $this->quarantine->errorFor('two', '2.0.0'));
        $this->assertSame([], glob($this->dir . '/*.tmp'));
    }

    public function testAnEntryOfAnotherVersionIsIgnored(): void
    {
        $this->quarantine->record('mod', '1.0.0', 'boom');

        $this->assertSame('boom', $this->quarantine->errorFor('mod', '1.0.0'));
        $this->assertNull($this->quarantine->errorFor('mod', '1.0.1'));
        $this->assertNull($this->quarantine->errorFor('other', '1.0.0'));
    }

    public function testACorruptFileIsTreatedAsEmpty(): void
    {
        mkdir($this->dir, 0775, true);
        file_put_contents($this->dir . '/quarantine.json', '{oops');

        $this->assertNull($this->quarantine->errorFor('mod', '1.0.0'));
    }
}
