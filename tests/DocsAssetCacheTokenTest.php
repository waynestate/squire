<?php

declare(strict_types=1);

namespace Waynestate\Squire\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Waynestate\Squire\Squire;

/**
 * The docs builder's cache token: every page links the kit's docs.css and docs.js with a ?v= token, the first 10 hex
 * characters of the sha256 of the file's bytes, so a deploy changes the URL of a file that changed and leaves the
 * URL of a file that did not, instead of waiting out the browser's cache lifetime.
 */
final class DocsAssetCacheTokenTest extends SquireTestCase
{
    private static function generator(): string
    {
        return dirname(Squire::templatesDir()) . '/bin/docs-site.php';
    }

    /** @return array{code: int, stdout: string, stderr: string} */
    private function invoke(array $args): array
    {
        $process = proc_open(
            array_merge([PHP_BINARY, self::generator()], $args),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** A temp copy of the docs-site fixture with the generator and kit synced in, built once. */
    private function repo(): string
    {
        $dir = $this->tempDir();
        $from = dirname(__DIR__) . '/tests/fixtures/docs-site';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($from))), '/');
            $this->put($dir, $relative, (string) file_get_contents($file->getPathname()));
        }
        $result = $this->invoke(['--sync-to=' . $dir]);
        self::assertSame(0, $result['code'], $result['stderr']);
        $result = $this->invoke(['--root=' . $dir]);
        self::assertSame(0, $result['code'], $result['stderr']);

        return $dir;
    }

    /** Every built page, by site/docs/ relative path, for whole-tree comparison. */
    private function pages(string $dir): array
    {
        $root = $dir . '/site/docs';
        $out = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || strtolower($file->getExtension()) !== 'html') {
                continue;
            }
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            $out[$relative] = (string) file_get_contents($file->getPathname());
        }
        ksort($out);

        return $out;
    }

    public function testEveryPageLinksTheKitWithATenHexToken(): void
    {
        $dir = $this->repo();
        $pages = $this->pages($dir);
        self::assertNotSame([], $pages);
        foreach ($pages as $relative => $page) {
            self::assertMatchesRegularExpression('/<link rel="stylesheet" href="(?:\.\.\/)+assets\/docs\.css\?v=[0-9a-f]{10}">/', $page, $relative);
            self::assertMatchesRegularExpression('/<script src="(?:\.\.\/)+assets\/docs\.js\?v=[0-9a-f]{10}" defer><\/script>/', $page, $relative);
        }
    }

    public function testTheTokenIsTheFirstTenOfTheSha256OfTheWrittenFile(): void
    {
        $dir = $this->repo();
        $root = $this->pages($dir)['index.html'];
        if (preg_match('/assets\/docs\.css\?v=([0-9a-f]{10})"/', $root, $css) !== 1) {
            self::fail('the root page has no tokened docs.css link');
        }
        if (preg_match('/assets\/docs\.js\?v=([0-9a-f]{10})"/', $root, $js) !== 1) {
            self::fail('the root page has no tokened docs.js link');
        }
        self::assertSame(substr(hash_file('sha256', $dir . '/site/assets/docs.css'), 0, 10), $css[1]);
        self::assertSame(substr(hash_file('sha256', $dir . '/site/assets/docs.js'), 0, 10), $js[1]);
    }

    public function testAChangedCssGetsANewTokenAndTheJsKeepsItsOwn(): void
    {
        $dir = $this->repo();
        $cssPath = $dir . '/site/assets/docs.css';
        $cssTokenBefore = substr(hash_file('sha256', $cssPath), 0, 10);
        $jsToken = substr(hash_file('sha256', $dir . '/site/assets/docs.js'), 0, 10);

        // Flip one byte of the kit css: the build reports the drift, but still rewrites the pages with the new token.
        $bytes = (string) file_get_contents($cssPath);
        $position = strpos($bytes, ' ');
        self::assertIsInt($position);
        $bytes[$position] = '!';
        file_put_contents($cssPath, $bytes);
        $result = $this->invoke(['--root=' . $dir]);
        self::assertSame(1, $result['code']);
        self::assertStringContainsString('differs from Squire', $result['stderr']);

        $cssTokenAfter = substr(hash_file('sha256', $cssPath), 0, 10);
        self::assertNotSame($cssTokenBefore, $cssTokenAfter);
        foreach ($this->pages($dir) as $relative => $page) {
            self::assertStringContainsString('assets/docs.css?v=' . $cssTokenAfter . '">', $page, $relative);
            self::assertStringContainsString('assets/docs.js?v=' . $jsToken . '" defer>', $page, $relative);
        }
    }
}
