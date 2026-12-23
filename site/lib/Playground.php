<?php

declare(strict_types=1);

namespace TlaPhp\Site;

/**
 * What playground.html needs: the examples with what `tla php` says about them on this computer, TLA-PHP itself in one
 * file, and PHP compiled to WebAssembly, which comes from npm.
 */
final class Playground
{
    /** The same in the browser and here. The time and the memory are those that a phone can spare. */
    public const array OPTIONS = ['--max-seconds', '30', '--memory', '1G'];
    private const string PACKAGE = 'node_modules/@php-wasm/web-8-4';
    /** @var array<string, array{string, string, string}> the file of an example, what it is called, what is wrong in it and what the fix does */
    private const array EXAMPLES = [
        'Stock' => ['The last one, sold twice', 'Two requests read the stock before either of them takes one. Plain PDO.', 'The database looks at the stock and takes one in a single statement.'],
        'Station' => ['A reserved bike is gone', 'One class and one user. The methods are right one by one, and wrong in this order.', 'Who comes without a reservation only gets a bike that nobody reserved.'],
        'Refund' => ['A job that runs twice', 'The queue of Laravel delivers a refund again, and the customer gets the money again.', 'The job locks the order, and stops when the refund was made already.'],
        'Views' => ['A lost update, without a rule', 'Two views are counted as one. Nobody wrote a rule: one after the other, it cannot end like this.', 'The database adds one to the number that is there now.'],
    ];

    public function __construct(private readonly string $root, private readonly string $site)
    {
    }

    /** @return list<string> what is missing */
    public function getProblems(): array
    {
        return array_values(array_filter([
            is_file("{$this->root}/vendor/nikic/php-parser/LICENSE") ? '' : 'The playground needs `composer install` in the root of the repository',
            is_file("{$this->site}/" . self::PACKAGE . '/LICENSE') ? '' : 'The playground needs `npm install --prefix site`',
        ]));
    }

    /** @return list<array{name: string, title: string, versions: list<array{text: string, file: string, code: string, exit: int, output: string}>}> */
    public function getExamples(): array
    {
        $examples = [];
        foreach (self::EXAMPLES as $name => [$title, $bug, $fix]) {
            $examples[] = ['name' => $name, 'title' => $title, 'versions' => [['text' => $bug] + $this->record("{$name}.php"), ['text' => $fix] + $this->record("{$name}Fixed.php")]];
        }
        return $examples;
    }

    /** @return array{file: string, code: string, exit: int, output: string} */
    private function record(string $file): array
    {
        $command = [PHP_BINARY, '-d', 'xdebug.mode=off', "{$this->root}/bin/tla", 'php', $file, ...self::OPTIONS];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, "{$this->site}/playground") ?: throw new \RuntimeException('PHP did not start');
        $output = (string) stream_get_contents($pipes[1]);
        $exit = proc_close($process);
        if ($exit !== (str_ends_with($file, 'Fixed.php') ? 0 : 12)) {
            throw new \RuntimeException("{$file} ended with {$exit}:\n{$output}");
        }
        return ['file' => $file, 'code' => (string) file_get_contents("{$this->site}/playground/{$file}"), 'exit' => $exit, 'output' => $output];
    }

    /** @return string TLA-PHP and the parser that it needs, as JSON: each path with its text */
    public function getArchive(): string
    {
        $files = [];
        foreach (['bin/tla', 'LICENSE', 'THIRD-PARTY.md', 'src', 'stubs', 'modules', 'vendor/nikic/php-parser/LICENSE', 'vendor/nikic/php-parser/lib'] as $path) {
            $full = "{$this->root}/{$path}";
            $found = is_dir($full) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS)) : [new \SplFileInfo($full)];
            foreach ($found as $file) {
                $files[substr($file->getPathname(), strlen($this->root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        // That of Composer on this computer also loads what only the tests need.
        $files['vendor/autoload.php'] = <<<'PHP'
            <?php
            spl_autoload_register(static function (string $class): void {
                foreach (['TlaPhp\\' => '/src/', 'PhpParser\\' => '/vendor/nikic/php-parser/lib/PhpParser/'] as $prefix => $directory) {
                    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . $directory . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php')) {
                        require $file;
                    }
                }
            });
            PHP;
        ksort($files);
        return json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> the files of PHP, by their name on the site */
    public function getPhp(): array
    {
        $package = "{$this->site}/" . self::PACKAGE;
        $loader = (string) file_get_contents("{$package}/asyncify/php_8_4.js");
        if (preg_match("~new URL\('\./([\w/]+\.wasm)'~", $loader, $match) !== 1) {
            throw new \RuntimeException('The package of PHP does not say where its .wasm file is');
        }
        return [
            'php.js' => $loader,
            'php.wasm' => (string) file_get_contents("{$package}/asyncify/{$match[1]}"),
            'LICENSE.txt' => (string) file_get_contents("{$package}/LICENSE"),
            'NOTICE.txt' => (string) file_get_contents("{$this->site}/playground/NOTICE.txt"),
        ];
    }

    /** @return array{package: string, php: string} the versions, for the page */
    public function getVersions(): array
    {
        $package = "{$this->site}/" . self::PACKAGE;
        preg_match("~phpVersionString = '([\d.]+)'~", (string) file_get_contents("{$package}/asyncify/php_8_4.js"), $match);
        return ['package' => json_decode((string) file_get_contents("{$package}/package.json"), true, flags: JSON_THROW_ON_ERROR)['version'], 'php' => $match[1] ?? '8.4'];
    }
}
