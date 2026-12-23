<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What spl_autoload_register() and its like do. */
final class Autoload
{
    private const array CLASSES = ['AppendIterator', 'ArrayIterator', 'ArrayObject', 'BadFunctionCallException', 'BadMethodCallException', 'CachingIterator', 'CallbackFilterIterator', 'DirectoryIterator', 'DomainException', 'EmptyIterator', 'FilesystemIterator', 'FilterIterator', 'GlobIterator', 'InfiniteIterator', 'InvalidArgumentException', 'IteratorIterator', 'LengthException', 'LimitIterator', 'LogicException', 'MultipleIterator', 'NoRewindIterator', 'OuterIterator', 'OutOfBoundsException', 'OutOfRangeException', 'OverflowException', 'ParentIterator', 'RangeException', 'RecursiveArrayIterator', 'RecursiveCachingIterator', 'RecursiveCallbackFilterIterator', 'RecursiveDirectoryIterator', 'RecursiveFilterIterator', 'RecursiveIterator', 'RecursiveIteratorIterator', 'RecursiveRegexIterator', 'RecursiveTreeIterator', 'RegexIterator', 'RuntimeException', 'SeekableIterator', 'SplDoublyLinkedList', 'SplFileInfo', 'SplFileObject', 'SplFixedArray', 'SplHeap', 'SplMinHeap', 'SplMaxHeap', 'SplObjectStorage', 'SplObserver', 'SplPriorityQueue', 'SplQueue', 'SplStack', 'SplSubject', 'SplTempFileObject', 'UnderflowException', 'UnexpectedValueException'];

    /** @var array<int, array{mixed, Lambda}> what was registered, and as a closure; the keys grow */
    private array $loaders = [];
    /** @var array<string, true> the classes that are looked for */
    private array $wanted = [];
    private string $extensions = '.inc,.php';

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /** @return array<int, array{mixed, Lambda}> */
    public function getLoaders(): array
    {
        return $this->loaders;
    }

    /** @param array<int, array{mixed, Lambda}> $loaders copies of those of this one */
    public function copy(array $loaders): self
    {
        $copy = clone $this;
        $copy->loaders = $loaders;
        return $copy;
    }

    public function isEmpty(): bool
    {
        return $this->loaders === [];
    }

    /** @param list<mixed> $args */
    public function call(string $name, array $args): mixed
    {
        switch ($name) {
            case 'spl_autoload_register':
                return $this->register($args[0] ?? 'spl_autoload', $args[1] ?? true, $args[2] ?? false);
            case 'spl_autoload_unregister':
                return $this->unregister($args[0]);
            case 'spl_autoload_functions':
                return array_values(array_map($this->describe(...), $this->loaders));
            case 'spl_autoload_extensions':
                return $this->extensions = $args[0] ?? $this->extensions;
            case 'spl_autoload_call':
                $this->ask($args[0], $args[0]);
                return null;
            case 'spl_classes':
                return array_combine(self::CLASSES, self::CLASSES);
            default:
                $this->load($args[0], $args[1] ?? $this->extensions);
                return null;
        }
    }

    /** Asks those that are registered for a class. They may change while they are asked. */
    public function find(string $name, string $given): ?ClassDef
    {
        $key = strtolower(ltrim($name, '\\'));
        if (isset($this->wanted[$key])) {
            return null;
        }
        $this->wanted[$key] = true;
        try {
            return $this->ask($name, $given);
        } finally {
            unset($this->wanted[$key]);
        }
    }

    private function ask(string $name, string $given): ?ClassDef
    {
        for ($at = array_key_first($this->loaders); $at !== null; $at = $this->after($at)) {
            $this->interpreter->callLoader($this->loaders[$at][1], $given);
            $class = $this->interpreter->program->findAgain($name);
            if ($class !== null) {
                return $class;
            }
        }
        return null;
    }

    private function after(int $at): ?int
    {
        foreach ($this->loaders as $index => $_) {
            if ($index > $at) {
                return $index;
            }
        }
        return null;
    }

    private function register(mixed $callback, bool $throws, bool $isFirst): bool
    {
        if (!$throws) {
            $this->interpreter->warn('spl_autoload_register(): Argument #2 ($do_throw) has been ignored, spl_autoload_register() will always throw', E_NOTICE);
        }
        $loader = $this->interpreter->toLambda($callback, $why) ?? $this->interpreter->refuseMissing($callback) ?? throw $this->interpreter->error('TypeError', "spl_autoload_register(): Argument #1 (\$callback) must be a valid callback or null, {$why}");
        if ($loader->native === 'spl_autoload_call') {
            throw $this->interpreter->error('ValueError', 'spl_autoload_register(): Argument #1 ($callback) must not be the spl_autoload_call() function');
        }
        if ($this->findLoader($callback, $loader) === null) {
            if ($isFirst) {
                $this->loaders = [[$callback, $loader], ...$this->loaders];
            } else {
                $this->loaders[] = [$callback, $loader];
            }
        }
        return true;
    }

    private function unregister(mixed $callback): bool
    {
        $loader = $this->interpreter->toLambda($callback, $why) ?? $this->interpreter->refuseMissing($callback) ?? throw $this->interpreter->error('TypeError', "spl_autoload_unregister(): Argument #1 (\$callback) must be a valid callback, {$why}");
        if ($loader->native === 'spl_autoload_call') {
            PHP_VERSION_ID >= 80500 && $this->interpreter->deprecate('spl_autoload_unregister(): Using spl_autoload_call() as a callback for spl_autoload_unregister() is deprecated, to remove all registered autoloaders, call spl_autoload_unregister() for all values returned from spl_autoload_functions()');
            $this->clear();
            return true;
        }
        $found = $this->findLoader($callback, $loader);
        if ($found === null) {
            return false;
        }
        unset($this->loaders[$found]);
        return true;
    }

    /** A new one gets a key after all that were here, also when those are gone. */
    private function clear(): void
    {
        foreach (array_keys($this->loaders) as $at) {
            unset($this->loaders[$at]);
        }
    }

    /** Whether it is a function without a name, and not what `f(...)` makes. */
    private static function isClosure(Lambda $loader): bool
    {
        return $loader->magic === null && $loader->function->node instanceof \PhpParser\Node\Expr;
    }

    private function findLoader(mixed $callback, Lambda $loader): ?int
    {
        foreach ($this->loaders as $index => [$other, $its]) {
            $isObject = $callback instanceof Obj || $other instanceof Obj;
            if (PHP_VERSION_ID >= 80600 && $isObject && !self::isClosure($loader) && !self::isClosure($its)) {
                // PHP 8.6 compares what `f(...)` calls, but for a method that __call() stands for.
                $isObject = $callback instanceof Obj !== $other instanceof Obj && ($loader->magic !== null || $its->magic !== null);
            }
            if ($isObject ? $callback === $other : $loader->native === $its->native && $loader->object === $its->object && self::scopeOf($loader) === self::scopeOf($its)
                && ($loader->function === $its->function || (($loader->native !== null || $loader->magic !== null) && $loader->function->name === $its->function->name))) {
                return $index;
            }
        }
        return null;
    }

    private static function scopeOf(Lambda $loader): ?string
    {
        return $loader->static ?? $loader->scope?->name;
    }

    /**
     * As spl_autoload_functions() writes it: an object as it is, any other callable by the function that is called.
     *
     * @param array{mixed, Lambda} $loader
     */
    private function describe(array $loader): mixed
    {
        [$callback, $lambda] = $loader;
        if ($callback instanceof Obj || $lambda->native !== null) {
            return $callback instanceof Obj ? $callback : $lambda->native;
        }
        $class = self::scopeOf($lambda);
        return $class === null ? $lambda->function->name : [$lambda->object ?? $class, $lambda->function->name];
    }

    /** What spl_autoload() does: includes the first file named like the class that has it. */
    private function load(string $name, string $extensions): void
    {
        $name = strtolower(str_starts_with($name, '\\') ? substr($name, 1) : $name);
        while ($extensions !== '') {
            [$extension, $extensions] = explode(',', $extensions, 2) + [1 => ''];
            $path = $this->interpreter->findIncluded(strtr($name, '\\', '/') . $extension);
            if ($path === null || !@is_file($path)) {
                continue;
            }
            $this->interpreter->includeOnce($path);
            if ($this->interpreter->program->findAgain($name) !== null) {
                return;
            }
        }
    }
}
