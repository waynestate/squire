<?php

declare(strict_types=1);

namespace Waynestate\Squire\Tests;

use DocsHighlight;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;
use SplFileInfo;
use Waynestate\Squire\Squire;

/**
 * Syntax highlighting in the docs builder: a fenced block in a known language carries hl-* token spans in the
 * committed page (no inline styles, no JavaScript), its text stays the literal byte for byte, and an untagged
 * block or an unknown language renders exactly as the core renderer always did. The kit colors every class,
 * and its fallback colors clear 4.5:1 on the kit's own code grounds.
 */
final class DocsHighlightTest extends SquireTestCase
{
    private static function generator(): string
    {
        return dirname(Squire::templatesDir()) . '/bin/docs-site.php';
    }

    private static function kitCss(): string
    {
        return (string) file_get_contents(dirname(Squire::templatesDir()) . '/kit/docs/docs.css');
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

    /** Builds a temp copy of the docs-site fixture with one extra guide page and returns that page's HTML. */
    private function page(string $markdown): string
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
        $sync = $this->invoke(['--sync-to=' . $dir]);
        self::assertSame(0, $sync['code'], $sync['stderr']);
        $this->put($dir, 'docs/guides/code.md', $markdown);
        /** @var array<string, mixed> $nav */
        $nav = json_decode((string) file_get_contents($dir . '/docs/nav.json'), true);
        $nav['items'][] = ['title' => 'Code', 'path' => 'guides/code'];
        $this->put($dir, 'docs/nav.json', json_encode($nav, JSON_PRETTY_PRINT) . "\n");
        $result = $this->invoke(['--root=' . $dir]);
        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringNotContainsString('finding:', $result['stderr']);

        return (string) file_get_contents($dir . '/site/docs/guides/code.html');
    }

    /** The inner HTML of the first code element carrying the given class attribute. */
    private static function codeBody(string $page, string $class): string
    {
        $open = '<code class="' . $class . '">';
        $start = strpos($page, $open);
        self::assertNotFalse($start, "no {$open} on the page");
        $start += strlen($open);
        $end = strpos($page, '</code>', $start);
        self::assertNotFalse($end);

        return substr($page, $start, $end - $start);
    }

    private static function loadBuilder(): void
    {
        require_once self::generator();
    }

    public function testTaggedBlockCarriesTokenSpansAndItsExactText(): void
    {
        $code = "\$user = User::find(42); // the first knight\nreturn '<b>&ok</b>';\n";
        $body = self::codeBody($this->page("# Code\n\n```php\n{$code}```\n"), 'language-php');

        self::assertStringContainsString('<span class="hl-comment">// the first knight</span>', $body);
        self::assertStringContainsString('<span class="hl-constant">42</span>', $body);
        self::assertStringContainsString('<span class="hl-keyword">return</span>', $body);
        self::assertStringContainsString('<span class="hl-type">User</span>', $body);
        // The text is the literal, escaped like the plain renderer escapes it: nothing lost, nothing raw.
        self::assertStringNotContainsString('<b>', $body);
        self::assertSame($code, html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5));
        self::assertStringNotContainsString('style=', $body);
    }

    public function testUntaggedAndUnknownBlocksStayPlain(): void
    {
        $page = $this->page("# Code\n\n```\ncomposer ci && echo <done>\n```\n\n```mermaid\ngraph LR\n  A --> B\n```\n\n```text\n\$ php -v\n```\n");

        self::assertStringContainsString("<pre tabindex=\"0\"><code>composer ci &amp;&amp; echo &lt;done&gt;\n</code></pre>", $page);
        self::assertStringContainsString("<pre tabindex=\"0\"><code class=\"language-mermaid\">graph LR\n  A --&gt; B\n</code></pre>", $page);
        self::assertStringContainsString("<pre tabindex=\"0\"><code class=\"language-text\">\$ php -v\n</code></pre>", $page);
        self::assertStringNotContainsString('hl-', $page);
    }

    public function testAliasesAndCaseReachTheSameGrammar(): void
    {
        $page = $this->page("# Code\n\n```sh\necho one\n```\n\n```BASH\necho two\n```\n\n```pwsh\nWrite-Output three\n```\n\n```yml\nstages: [test]\n```\n");

        self::assertStringContainsString('<span class="hl-function">echo</span> one', self::codeBody($page, 'language-sh'));
        self::assertStringContainsString('<span class="hl-function">echo</span> two', self::codeBody($page, 'language-BASH'));
        self::assertStringContainsString('<span class="hl-function">Write-Output</span> three', self::codeBody($page, 'language-pwsh'));
        self::assertStringContainsString('<span class="hl-property">stages</span>', self::codeBody($page, 'language-yml'));
    }

    public function testDiffLinesKeepTheirMarkInsideTheColor(): void
    {
        $body = self::codeBody($this->page("# Code\n\n```diff\n@@ -1 +1 @@\n-old helm\n+new helm\n same\n```\n"), 'language-diff');

        // The + and - stay in the text, inside the colored span, so a reader who cannot tell the colors apart
        // still reads which line went and which came.
        self::assertStringContainsString('<span class="hl-deleted">-old helm</span>', $body);
        self::assertStringContainsString('<span class="hl-inserted">+new helm</span>', $body);
        self::assertStringContainsString("\n same", $body);
    }

    public function testNoSpanCrossesALineBreak(): void
    {
        $code = "/*\n * A comment over\n * three lines\n */\n\$a = \"two\nlines\";\n";
        $body = self::codeBody($this->page("# Code\n\n```php\n{$code}```\n"), 'language-php');

        foreach (explode("\n", $body) as $line) {
            self::assertSame(substr_count($line, '<span '), substr_count($line, '</span>'), "unbalanced line: {$line}");
        }
        self::assertSame($code, html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5));
    }

    public function testTabPanelsAreHighlightedToo(): void
    {
        $page = $this->page("# Code\n\n```bash tab=\"sh\"\nexport HELM=1\n```\n\n```powershell tab=\"PowerShell\"\n\$env:HELM = 1\n```\n");

        self::assertStringContainsString('<span class="hl-keyword">export</span>', self::codeBody($page, 'language-bash'));
        self::assertStringContainsString('<span class="hl-variable">$env:HELM</span>', self::codeBody($page, 'language-powershell'));
    }

    public function testSyncNamesTheMissingDependency(): void
    {
        $dir = $this->tempDir();
        $this->put($dir, 'composer.json', "{\"require-dev\": {\"league/commonmark\": \"^2.10\"}}\n");
        $bare = $this->invoke(['--sync-to=' . $dir]);
        self::assertSame(0, $bare['code'], $bare['stderr']);
        self::assertStringContainsString('composer require --dev phiki/phiki', $bare['stdout']);

        $this->put($dir, 'composer.json', "{\"require-dev\": {\"league/commonmark\": \"^2.10\", \"phiki/phiki\": \"^2.2\"}}\n");
        $ready = $this->invoke(['--sync-to=' . $dir]);
        self::assertSame(0, $ready['code'], $ready['stderr']);
        self::assertStringNotContainsString('phiki', $ready['stdout']);
    }

    public function testScopeFolding(): void
    {
        self::loadBuilder();

        // A comment anywhere in the stack wins.
        self::assertSame('comment', DocsHighlight::classify(['source.php', 'comment.line.double-slash.php', 'punctuation.definition.comment.php']));
        // A shell word is an argument, not a string.
        self::assertNull(DocsHighlight::classify(['source.shell', 'meta.argument.shell', 'string.unquoted.argument.shell']));
        self::assertSame('attribute', DocsHighlight::classify(['source.shell', 'string.unquoted.argument.shell', 'constant.other.option.dash.shell']));
        // The innermost scope decides: a variable inside a string is a variable.
        self::assertSame('variable', DocsHighlight::classify(['source.shell', 'string.quoted.double.shell', 'variable.other.normal.shell']));
        self::assertSame('property', DocsHighlight::classify(['source.json', 'string.json', 'support.type.property-name.json']));
        // Operators and punctuation stay in the block's ink.
        self::assertNull(DocsHighlight::classify(['source.php', 'keyword.operator.assignment.php']));
        self::assertNull(DocsHighlight::classify(['source.php', 'punctuation.terminator.expression.php']));
        self::assertNull(DocsHighlight::grammarFor('mermaid'));
        self::assertSame('shellscript', DocsHighlight::grammarFor('language-sh'));
    }

    public function testTheKitColorsEveryClass(): void
    {
        self::loadBuilder();
        /** @var array<string, string|null> $rules */
        $rules = (new ReflectionClassConstant(DocsHighlight::class, 'RULES'))->getValue();
        $classes = array_unique(array_merge(['comment'], array_filter($rules, 'is_string')));
        $css = self::kitCss();

        foreach ($classes as $class) {
            self::assertMatchesRegularExpression('/\.hl-' . preg_quote($class, '/') . '\b/', $css, "docs.css never colors .hl-{$class}");
        }
    }

    public function testKitFallbacksClearAaOnTheKitsCodeGrounds(): void
    {
        $css = self::kitCss();
        preg_match_all('/^  --dk-hl-([a-z]+): light-dark\(var\(--[a-z0-9-]+, (#[0-9a-f]{6})\), var\(--[a-z0-9-]+, (#[0-9a-f]{6})\)\);$/m', $css, $pairs, PREG_SET_ORDER);
        self::assertCount(7, $pairs, 'every --dk-hl-* alias is a light-dark() pair of WayneUI tokens with hex fallbacks');
        // The kit's own code grounds (--dk-code-bg fallbacks) and the darkest and lightest slabs the stack's themes use.
        $light = ['#fafafa', '#ffffff', '#ebe6da', '#f1ebda'];
        $dark = ['#27272a', '#18181b', '#0f2420', '#1d1813', '#314842'];
        foreach ($pairs as [, $name, $onLight, $onDark]) {
            foreach ($light as $ground) {
                self::assertGreaterThanOrEqual(4.5, self::contrast($onLight, $ground), "--dk-hl-{$name} {$onLight} on {$ground}");
            }
            foreach ($dark as $ground) {
                self::assertGreaterThanOrEqual(4.5, self::contrast($onDark, $ground), "--dk-hl-{$name} {$onDark} on {$ground}");
            }
        }
    }

    private static function contrast(string $a, string $b): float
    {
        $luminance = static function (string $hex): float {
            $channels = array_map(static function (string $pair): float {
                $c = hexdec($pair) / 255;

                return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $x = $luminance($a);
        $y = $luminance($b);

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
