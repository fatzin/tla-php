<?php

declare(strict_types=1);

namespace TlaPhp\Tests;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/**
 * Runs the examples of the documentation. A comment before a block of PHP says what comes out:
 * `<!-- tla: exit 12 -->`, or `<!-- tla: exit 0; replaces Coupons::redeem -->` for a method that goes into the last
 * complete example.
 */
final class DocsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    #[DataProvider('examples')]
    public function testAnExampleDoesWhatItSays(string $code, int $expected): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'tla-docs-') . '.php';
        file_put_contents($file, $code);
        [$out, $errors] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        try {
            $exit = (new Application($out, $errors))->run(['php', $file]);
        } finally {
            unlink($file);
            unlink(substr($file, 0, -4));
        }
        self::assertSame($expected, $exit, stream_get_contents($out, offset: 0) . stream_get_contents($errors, offset: 0));
    }

    /** @return iterable<string, array{string, int}> */
    public static function examples(): iterable
    {
        foreach (self::getPages() as $name => $text) {
            preg_match_all('/<!-- tla: exit (\d+)(?:; replaces (\w+)::(\w+))? -->\n```php\n(.*?)\n```/s', $text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            $whole = '';
            foreach ($blocks as [[, $at], [$exit], [$class], [$method], [$code]]) {
                $line = substr_count($text, "\n", 0, $at) + 1;
                if ($class === '') {
                    $whole = $code;
                }
                yield "{$name}:{$line}" => [$class === '' ? $code : self::replace($whole, $class, $method, $code), (int) $exit];
            }
        }
    }

    private static function replace(string $whole, string $class, string $method, string $code): string
    {
        $finder = new NodeFinder();
        $tree = (new ParserFactory())->createForHostVersion()->parse($whole) ?? [];
        $node = $finder->findFirst($tree, static fn (Node $node) => $node instanceof Node\Stmt\Class_ && $node->name?->toString() === $class);
        $old = $node instanceof Node\Stmt\Class_ ? $node->getMethod($method) : null;
        self::assertNotNull($old, "The example has no {$class}::{$method}()");
        return substr($whole, 0, $old->getStartFilePos()) . $code . substr($whole, $old->getEndFilePos() + 1);
    }

    /** The front page of the site shows what TLA-PHP makes of its example. */
    public function testTheExampleOfTheSiteIsWhatTheToolSays(): void
    {
        $examples = self::ROOT . '/site/examples';
        $before = (string) getcwd();
        $directory = (string) tempnam(sys_get_temp_dir(), 'tla-site-');
        unlink($directory);
        mkdir($directory);
        $run = static function (int $expected, string ...$arguments): string {
            [$out, $errors] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
            self::assertSame($expected, (new Application($out, $errors))->run(array_values($arguments)), (string) stream_get_contents($errors, offset: 0));
            return (string) stream_get_contents($out, offset: 0);
        };
        try {
            $run(0, 'php', "{$examples}/Cart.php", '--write', $directory);
            $run(12, 'check', '-continue', '-dump', 'dot,actionlabels', "{$directory}/Cart.dot", "{$directory}/Cart.tla");
            self::assertFileEquals("{$directory}/Cart.tla", "{$examples}/Cart.tla");
            self::assertFileEquals("{$directory}/Cart.dot", "{$examples}/Cart.dot");
            chdir($examples);
            $said = json_decode($run(12, 'php', 'Cart.php', '--json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(json_decode((string) file_get_contents("{$examples}/Cart.json"), true, flags: JSON_THROW_ON_ERROR)['trace'], $said['trace']);
        } finally {
            chdir($before);
            array_map(unlink(...), array_filter(["{$directory}/Cart.tla", "{$directory}/Cart.cfg", "{$directory}/Cart.dot"], is_file(...)));
            rmdir($directory);
        }
    }

    /** Every link to a file, and to a heading of one, leads somewhere. */
    public function testLinksLeadSomewhere(): void
    {
        $pages = self::getPages();
        $broken = [];
        foreach ($pages as $name => $text) {
            preg_match_all('/\]\((?!https?:)([^)#\s]*)(?:#([^)\s]+))?\)/', (string) preg_replace('/```.*?```/s', '', $text), $links, PREG_SET_ORDER);
            foreach ($links as $link) {
                $path = $link[1] === '' ? self::ROOT . "/{$name}" : dirname(self::ROOT . "/{$name}") . "/{$link[1]}";
                if (!file_exists($path) || (isset($link[2]) && !in_array($link[2], self::getAnchors((string) file_get_contents($path)), true))) {
                    $broken[] = "{$name}: {$link[0]}";
                }
            }
        }
        self::assertSame([], $broken);
    }

    /** @return list<string> as GitHub names headings */
    private static function getAnchors(string $text): array
    {
        preg_match_all('/^#+ (.+)$/m', (string) preg_replace('/^```.*?^```/ms', '', $text), $headings);
        return array_map(static fn (string $heading) => str_replace(' ', '-', (string) preg_replace('/[^\w\- ]/u', '', mb_strtolower($heading))), $headings[1]);
    }

    /** @return array<string, string> */
    private static function getPages(): array
    {
        $pages = [];
        foreach (['llms.txt', '*.md', 'docs/*.md', 'docs/*/*.md', 'skills/*/*.md', 'skills/*/*/*.md'] as $pattern) {
            foreach (glob(self::ROOT . "/{$pattern}") ?: [] as $file) {
                $pages[substr($file, strlen(self::ROOT) + 1)] = (string) file_get_contents($file);
            }
        }
        return $pages;
    }
}
