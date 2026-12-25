<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/** La documentation longue vit dans le wiki : aucun fichier du dépôt ne doit renvoyer à une page qui n'existe pas. */
final class DocReferencesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testCodeCitesOnlyExistingDocs(): void
    {
        $dead = [];
        $seen = 0;
        foreach (['src', 'scripts'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!in_array($file->getExtension(), ['php', 'ps1', 'sh', 'tpl'], true)) {
                    continue;
                }
                $seen++;
                preg_match_all('~\bdocs/[\w./-]+\.md\b~', (string) file_get_contents($file->getPathname()), $m);
                foreach ($m[0] as $path) {
                    if (!is_file(self::ROOT . '/' . $path)) {
                        $dead[] = $file->getFilename() . ' → ' . $path;
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $seen);
        $this->assertSame([], $dead);
    }

    public function testMarkdownLinksPointToExistingFiles(): void
    {
        $dead  = [];
        $files = array_merge(glob(self::ROOT . '/{README,CONTRIBUTING,SECURITY}.md', GLOB_BRACE) ?: [], glob(self::ROOT . '/docs/i18n/{README,CONTRIBUTING,SECURITY}.*.md', GLOB_BRACE) ?: []);
        $this->assertCount(9, $files);
        foreach ($files as $file) {
            preg_match_all('~\]\((?![a-z]+:|#)([^)\s#]+)~', (string) file_get_contents($file), $m);
            foreach ($m[1] as $link) {
                // .wiki est un sous-module : absent d'un clone simple, et son lien ne mène nulle part sur GitHub.
                if (str_starts_with($link, '.wiki') || !file_exists(dirname($file) . '/' . $link)) {
                    $dead[] = basename($file) . ' → ' . $link;
                }
            }
        }

        $this->assertSame([], $dead);
    }
}
