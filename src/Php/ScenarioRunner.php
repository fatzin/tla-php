<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Error\TlaError;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Run\AttributeRules;
use TlaPhp\Php\Run\ClassDef;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\World\Explorer;
use TlaPhp\Php\Run\World\ScenarioReport;

/** Finds the classes with #[Scenario] in a file or directory and runs them. */
final class ScenarioRunner
{
    /** @var list<array{Program, ClassDef}> */
    private array $scenarios = [];

    /**
     * @param array<string, mixed> $settings given on the command line, over those of the attributes
     * @param (\Closure(string): void)|null $onProgress
     * @param string|null $project the directory of the application, when the scenarios are not inside of it
     */
    public function __construct(string $path, ?string $class, private readonly array $settings, private readonly int $maxStates, private readonly ?\Closure $onProgress, ?string $project = null)
    {
        foreach (self::getFiles($path) as $file) {
            // Without this text there is nothing to find, whatever else the file has.
            if (!str_contains((string) @file_get_contents($file), 'Scenario')) {
                continue;
            }
            $program = new Program($file, hasScenario: true, project: $project);
            foreach ($program->getClassNames($file) as $name) {
                $position = strrpos($name, '\\');
                if ($class !== null && ltrim($class, '\\') !== $name && $class !== substr($name, $position === false ? 0 : $position + 1)) {
                    continue;
                }
                $found = $program->find($name);
                if ($found !== null && self::isScenario($program, $found)) {
                    $this->scenarios[] = [$program, $found];
                }
            }
        }
    }

    /** @return list<string> */
    private static function getFiles(string $path): array
    {
        if (!is_dir($path)) {
            return is_file($path) ? [$path] : [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && !str_contains($file->getPathname(), '/vendor/')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    private static function isScenario(Program $program, ClassDef $class): bool
    {
        AttributeRules::needOwn($class, $program);
        foreach ($class->node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = $attribute->name->toString();
                if ($name === Scenario::class) {
                    return true;
                }
            }
        }
        return false;
    }

    public function hasScenarios(): bool
    {
        return $this->scenarios !== [];
    }

    /** @return iterable<string, ScenarioReport|TlaError> the result of each, by class name */
    public function run(): iterable
    {
        while ($this->scenarios !== []) {
            [$program, $class] = array_shift($this->scenarios);
            $name = $class->name;
            try {
                $result = (new Explorer($program, $class, $this->settings, $this->maxStates, $this->onProgress))->run();
            } catch (TlaError $error) {
                $result = $error instanceof PhpSourceError ? RealCode::advise($program, $error) : $error;
            }
            unset($program, $class, $error);
            if ($this->scenarios !== []) {
                gc_collect_cycles(); // its states refer to each other, and take more memory than anything else
                gc_mem_caches();
            }
            yield $name => $result;
        }
    }
}
