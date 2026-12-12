<?php

declare(strict_types=1);

namespace Waynestate\Squire\Tests;

use Waynestate\Squire\Squire;

/**
 * The builder's destination under --sync-to: the repo's own copy is updated where it lives (bin/docs-site.php, or a
 * single copy one level down such as site-build/bin/docs-site.php), --sync-bin names the path, and a second copy is
 * never written.
 */
final class DocsSyncToTest extends SquireTestCase
{
    private static function generator(): string
    {
        return dirname(Squire::templatesDir()) . '/bin/docs-site.php';
    }

    /** Calls docs_site_sync in process; the tool's stdout lines are ignored on purpose. */
    private function sync(string $repo, ?string $bin = null): int
    {
        require_once self::generator();

        return docs_site_sync($repo, $bin);
    }

    public function testExistingBinCopyIsUpdatedInPlace(): void
    {
        $dir = $this->tempDir();
        $this->put($dir, 'bin/docs-site.php', "<?php\n// an older copy of the builder.\n");
        self::assertSame(0, $this->sync($dir));
        self::assertFileExists($dir . '/bin/docs-site.php');
        self::assertStringContainsString('docs_site_sync', (string) file_get_contents($dir . '/bin/docs-site.php'));
        self::assertFileExists($dir . '/site/assets/docs.css');
    }

    public function testSingleNestedCopyIsFoundAndNoSecondCopyIsWritten(): void
    {
        $dir = $this->tempDir();
        $this->put($dir, 'site-build/bin/docs-site.php', "<?php\n// an older copy of the builder.\n");
        self::assertSame(0, $this->sync($dir));
        self::assertFileExists($dir . '/site-build/bin/docs-site.php');
        self::assertStringContainsString('docs_site_sync', (string) file_get_contents($dir . '/site-build/bin/docs-site.php'));
        self::assertFileDoesNotExist($dir . '/bin/docs-site.php');
    }

    public function testSyncBinNamesTheDestination(): void
    {
        $dir = $this->tempDir();
        self::assertSame(0, $this->sync($dir, 'tools/docs-site.php'));
        self::assertFileExists($dir . '/tools/docs-site.php');
        self::assertStringContainsString('docs_site_sync', (string) file_get_contents($dir . '/tools/docs-site.php'));
        self::assertFileDoesNotExist($dir . '/bin/docs-site.php');
    }

    public function testSyncBinRefusesToLeaveTheRepo(): void
    {
        $dir = $this->tempDir();
        foreach (['../x.php', '/etc/docs-site.php'] as $bin) {
            try {
                $this->sync($dir, $bin);
                self::fail("docs_site_sync accepted --sync-bin={$bin}");
            } catch (\DocsSiteError $error) {
                self::assertStringContainsString('--sync-bin', $error->getMessage());
            }
        }
    }
}
