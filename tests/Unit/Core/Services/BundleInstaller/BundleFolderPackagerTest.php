<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core\Services\BundleInstaller;

use kintai\Core\Services\BundleInstaller\BundleFolderPackager;
use PHPUnit\Framework\TestCase;

final class BundleFolderPackagerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kintai_packager_' . bin2hex(random_bytes(4));
        foreach (['src', 'tests', 'vendor/x', '.git'] as $d) {
            mkdir($this->dir . '/' . $d, 0755, true);
        }
        foreach (['bundle.json', 'src/A.php', 'tests/ATest.php', 'vendor/x/y.php', '.git/config'] as $f) {
            file_put_contents($this->dir . '/' . $f, 'x');
        }
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
        @unlink($this->dir . '.zip');
    }

    public function testPackagesLikeAGithubArchiveWithoutTheDevelopmentFolders(): void
    {
        BundleFolderPackager::package($this->dir, $this->dir . '.zip', 'sample');

        $zip = new \ZipArchive();
        $zip->open($this->dir . '.zip');
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        $this->assertSame(['kintai-bundle-sample/bundle.json', 'kintai-bundle-sample/src/A.php'], $names);
    }

    public function testReportsSyntaxErrorsWithTheirLine(): void
    {
        file_put_contents($this->dir . '/src/B.php', "<?php\n\nfunction (");

        $errors = BundleFolderPackager::syntaxErrors($this->dir);
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('src/B.php:3: ', $errors[0]);
    }

    public function testFingerprintFollowsTheFilesThatAreInstalled(): void
    {
        $before = BundleFolderPackager::fingerprint($this->dir);
        file_put_contents($this->dir . '/tests/ATest.php', 'changed, longer');
        $this->assertSame($before, BundleFolderPackager::fingerprint($this->dir));

        file_put_contents($this->dir . '/src/A.php', 'changed, longer');
        $this->assertNotSame($before, BundleFolderPackager::fingerprint($this->dir));
    }
}
