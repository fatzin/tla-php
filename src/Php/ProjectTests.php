<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node\Stmt;

/** The tests of a project that send its application a request that may change something, found in the text of their files. */
final class ProjectTests
{
    /** How a test of Laravel sends one. */
    private const string SENDS = '/->\s*(?:(?:post|put|patch|delete)\w*\s*\(\s*[^)\s]|(?:json|call)\w*\s*\(\s*[\'"](?:post|put|patch|delete)[\'"])/i';

    /** @var list<array{class: string, method: string, file: string, line: int}> */
    public array $sending = [];
    /** How many tests there are in all, also those that send nothing. */
    public int $count = 0;
    /** @var list<string> files with tests of Pest */
    public array $pest = [];

    public function __construct(private readonly string $root)
    {
    }

    /** @param string|null $path a file or a directory of tests, or null for all of them */
    public function find(?string $path): void
    {
        $path = $path === null ? null : realpath($path);
        foreach ($path === false ? [] : ($path === null ? $this->listDirectories() : [$path]) as $place) {
            $files = is_file($place) ? [$place] : [];
            if (is_dir($place)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($place, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if (str_ends_with((string) $file, '.php') && !str_contains((string) $file, '/vendor/')) {
                        $files[] = (string) $file;
                    }
                }
            }
            sort($files);
            array_map($this->read(...), $files);
        }
    }

    /**
     * What phpunit.xml puts into the environment, such as keys of services. Where the application keeps its data stays
     * as .env says: a test has it in memory, where nobody meets anybody.
     *
     * @return array<string, string>
     */
    public function readEnvironment(): array
    {
        $found = [];
        preg_match_all('~<(?:env|server)\s([^>]*)/?>~', $this->readSettings(), $matches);
        foreach ($matches[1] as $attributes) {
            if (preg_match('/\bname="([^"]*)"/', $attributes, $name) === 1 && preg_match('/\bvalue="([^"]*)"/', $attributes, $value) === 1
                && preg_match('/^(DB_|DATABASE_URL|REDIS_|CACHE_(DRIVER|STORE)|SESSION_(DRIVER|CONNECTION|STORE)|QUEUE_|APP_\w+_CACHE$)/', $name[1]) !== 1) {
                $found[$name[1]] = html_entity_decode($value[1], ENT_QUOTES | ENT_XML1);
            }
        }
        return $found;
    }

    private function readSettings(): string
    {
        foreach (['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'] as $name) {
            if (is_file("{$this->root}/{$name}")) {
                return (string) preg_replace('/<!--.*?-->/s', '', (string) file_get_contents("{$this->root}/{$name}"));
            }
        }
        return '';
    }

    /** @return list<string> those of phpunit.xml, or tests/ */
    private function listDirectories(): array
    {
        $found = [];
        $settings = $this->readSettings();
        preg_match_all('~<directory[^>]*>\s*([^<]+?)\s*</directory>~', (string) preg_replace('~^.*<testsuites>|</testsuites>.*$~s', '', $settings), $matches);
        foreach (str_contains($settings, '<testsuites>') ? $matches[1] : [] as $directory) {
            array_push($found, ...(glob("{$this->root}/" . preg_replace('~^\./~', '', $directory), GLOB_ONLYDIR) ?: []));
        }
        $found = $found === [] ? ["{$this->root}/tests"] : $found;
        // One may be inside another.
        return array_values(array_unique(array_filter($found, static fn (string $one) => array_filter($found, static fn (string $other) => str_starts_with($one, "{$other}/")) === [])));
    }

    private function read(string $file): void
    {
        $text = (string) file_get_contents($file);
        if (preg_match('/^\s*(it|test)\s*\(/m', $text) === 1) {
            $this->pest[] = $file;
            return;
        }
        if (preg_match('/^\s*(?:final\s+)?class\s/m', $text) !== 1 || stripos($text, 'test') === false) {
            return;
        }
        try {
            $statements = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion()->parse($text) ?? [];
        } catch (\PhpParser\Error) {
            return;
        }
        $traverser = new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\NameResolver());
        foreach ((new \PhpParser\NodeFinder())->findInstanceOf($traverser->traverse($statements), Stmt\Class_::class) as $class) {
            if ($class->namespacedName !== null && !$class->isAbstract()) {
                $this->readClass($class, $text, $file);
            }
        }
    }

    private function readClass(Stmt\Class_ $class, string $text, string $file): void
    {
        $sends = [];
        foreach ($class->getMethods() as $method) {
            $body = substr($text, $method->getStartFilePos(), $method->getEndFilePos() - $method->getStartFilePos());
            $sends[$method->name->toString()] = [preg_match(self::SENDS, $body) === 1, $body];
        }
        foreach ($class->getMethods() as $method) {
            if (!self::isTest($method)) {
                continue;
            }
            $this->count++;
            [$isSending, $body] = $sends[$method->name->toString()];
            foreach ($isSending ? [] : $sends as $name => [$helps]) {
                $isSending = $isSending || $helps && preg_match('/(->|::)\s*' . preg_quote($name, '/') . '\s*\(/', $body) === 1;
            }
            if ($isSending) {
                $this->sending[] = ['class' => (string) $class->namespacedName, 'method' => $method->name->toString(), 'file' => $file, 'line' => $method->name->getStartLine()];
            }
        }
    }

    private static function isTest(Stmt\ClassMethod $method): bool
    {
        if (!$method->isPublic() || $method->isStatic()) {
            return false;
        }
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->toString() === 'PHPUnit\Framework\Attributes\Test') {
                    return true;
                }
            }
        }
        return str_starts_with($method->name->toLowerString(), 'test') || preg_match('/\*\s*@test\b/', (string) $method->getDocComment()?->getText()) === 1;
    }
}
