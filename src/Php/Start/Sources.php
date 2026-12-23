<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use TlaPhp\Php\Run\English;
use TlaPhp\Php\Run\Glob;

/** The classes that a project itself declares, read but never run. */
final class Sources
{
    /** @var array<string, array{name: string, file: string, node: Stmt\ClassLike}> by lowercase name */
    public array $classes = [];
    /** @var list<string> */
    public array $directories = [];
    /** @var list<string> files that do not parse */
    public array $broken = [];
    /** @var array<string, list<string>> the classes that implement or extend another one, by its lowercase name */
    private array $children = [];

    /** @var array<string, array{name: string, file: string, node: Stmt\ClassLike}> functions and pages, by name */
    private array $functions = [];

    /** @var array<string, array<string, true>>|null */
    private ?array $migrated = null;

    public function __construct(public readonly string $root)
    {
        foreach (self::findDirectories($root) as $directory) {
            $this->directories[] = $directory;
            $this->read("{$root}/{$directory}");
        }
        foreach ($this->classes as $class) {
            foreach (self::getParents($class['node']) as $parent) {
                $this->children[strtolower($parent)][] = $class['name'];
            }
        }
    }

    /** @return list<string> those of composer.json that are not for tests, or else the usual ones */
    private static function findDirectories(string $root): array
    {
        $composer = json_decode((string) @file_get_contents("{$root}/composer.json"), true);
        $found = [];
        foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $paths) {
            foreach ((array) $paths as $path) {
                $found[] = rtrim((string) $path, '/');
            }
        }
        $found = array_filter($found, static fn (string $path) => preg_match('~^(database|tests?|scenarios)(/|$)~i', $path) !== 1);
        // The directories of Yii, CodeIgniter and of projects without an autoloader.
        array_push($found, ...($found === [] ? ['src', 'app', 'controllers', 'models', 'services', 'components', 'common', 'frontend', 'backend', 'console', 'commands'] : []));
        $found = array_values(array_filter(array_unique($found), static fn (string $path) => $path !== '' && is_dir("{$root}/{$path}")));
        return $found === [] ? ['.'] : $found;
    }

    private function read(string $directory): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $skip = static fn (\SplFileInfo $file): bool => !in_array($file->getFilename(), ['vendor', 'node_modules', 'var', 'cache', 'storage', 'tests', 'scenarios', 'Migrations'], true) && !str_starts_with($file->getFilename(), '.');
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), $skip));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $text = (string) @file_get_contents($file->getPathname());
            try {
                $statements = $parser->parse($text) ?? [];
            } catch (Error) {
                $this->broken[] = $file->getPathname();
                continue;
            }
            $traverser = new NodeTraverser(new NameResolver());
            $statements = $traverser->traverse($statements);
            $this->readFunctions($statements, $file->getPathname());
            foreach ((new NodeFinder())->findInstanceOf($statements, Stmt\ClassLike::class) as $node) {
                if ($node->namespacedName !== null) {
                    $name = $node->namespacedName->toString();
                    $this->classes[strtolower($name)] ??= ['name' => $name, 'file' => $file->getPathname(), 'node' => $node];
                }
            }
        }
        ksort($this->classes);
    }

    /**
     * A function is kept as a class with only __invoke(), whose name is `pay()`: what reads methods reads functions too.
     *
     * @param array<Stmt> $statements
     */
    private function readFunctions(array $statements, string $file): void
    {
        foreach ((new NodeFinder())->findInstanceOf($statements, Stmt\Function_::class) as $function) {
            $name = ($function->namespacedName?->toString() ?? $function->name->toString()) . '()';
            $method = new Stmt\ClassMethod('__invoke', ['flags' => \PhpParser\Modifiers::PUBLIC, 'params' => $function->params, 'returnType' => $function->returnType, 'stmts' => $function->stmts], $function->getAttributes());
            $this->functions[strtolower($name)] ??= ['name' => $name, 'file' => $file, 'node' => new Stmt\Class_(null, ['stmts' => [$method]], $function->getAttributes())];
        }
    }

    /** The statements of a file that is run as it is, such as a page, in the same way: its class is the file, from the root. */
    public function addPage(string $page): ?string
    {
        $file = "{$this->root}/{$page}";
        $name = strtolower($page);
        if (!isset($this->functions[$name])) {
            try {
                $statements = (new ParserFactory())->createForHostVersion()->parse((string) @file_get_contents($file)) ?? [];
            } catch (Error) {
                return null;
            }
            $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);
            $this->readFunctions($statements, $file);
            $inner = [];
            foreach ($statements as $statement) {
                array_push($inner, ...($statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement]));
            }
            $lines = ['startLine' => 1, 'endLine' => 1];
            $method = new Stmt\ClassMethod('__invoke', ['flags' => \PhpParser\Modifiers::PUBLIC, 'stmts' => $inner], $lines);
            $this->functions[$name] = ['name' => $page, 'file' => $file, 'node' => new Stmt\Class_(null, ['stmts' => [$method]], $lines)];
        }
        return $page;
    }

    /** @return array{name: string, file: string, node: Stmt\ClassLike}|null */
    public function find(string $class): ?array
    {
        $name = strtolower(ltrim($class, '\\'));
        return $this->classes[$name] ?? $this->functions[$name] ?? null;
    }

    /** @return list<string> the full names that a short one, or the end of one, may mean */
    public function search(string $name): array
    {
        $name = ltrim($name, '\\');
        if ($this->find($name) !== null) {
            return [$this->find($name)['name']];
        }
        return array_values(array_map(static fn (array $class) => $class['name'], array_filter($this->classes, static fn (array $class) => str_ends_with(strtolower($class['name']), '\\' . strtolower($name)))));
    }

    /** @return list<string> */
    public static function getParents(Stmt\ClassLike $node): array
    {
        $parents = match (true) {
            $node instanceof Stmt\Class_ => [...($node->extends === null ? [] : [$node->extends]), ...$node->implements],
            $node instanceof Stmt\Interface_ => $node->extends,
            $node instanceof Stmt\Enum_ => $node->implements,
            default => [],
        };
        return array_values(array_map(static fn (Node\Name $name) => $name->toString(), $parents));
    }

    /** Whether a class is, extends or implements one whose full name matches, as far as the project's own code tells. */
    public function isA(string $class, string $pattern): bool
    {
        for ($open = [$class], $seen = []; $open !== [];) {
            $name = array_pop($open);
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
            $found = isset($seen[$name]) ? null : $this->find($name);
            $seen[$name] = true;
            array_push($open, ...($found === null ? [] : self::getParents($found['node'])));
        }
        return false;
    }

    /** The class that stands behind a type: itself, or the only one that implements it. */
    public function getImplementation(string $type): ?string
    {
        $found = $this->find($type);
        if ($found === null) {
            return null;
        }
        if ($found['node'] instanceof Stmt\Class_ && !$found['node']->isAbstract()) {
            return $found['name'];
        }
        $children = $this->children[strtolower($found['name'])] ?? [];
        return count($children) === 1 ? $this->getImplementation($children[0]) : null;
    }

    /** A Doctrine entity, or a model of Eloquent, Yii or CodeIgniter. */
    public function isRecord(string $class): bool
    {
        $found = $this->find($class);
        return $found !== null && $found['node'] instanceof Stmt\Class_ && !$found['node']->isAbstract() && ($this->isEntity($class) || $this->isModel($class));
    }

    public function isEntity(string $class): bool
    {
        $found = $this->find($class);
        return $found !== null && self::hasAttribute($found['node'], '~^Doctrine\\\\ORM\\\\Mapping\\\\Entity$~');
    }

    public function isModel(string $class): bool
    {
        return $this->isA($class, '~^(Illuminate\\\\Database\\\\Eloquent\\\\(Model|Relations\\\\Pivot)|Illuminate\\\\Foundation\\\\Auth\\\\User|yii\\\\db\\\\ActiveRecord|Yiisoft\\\\ActiveRecord\\\\ActiveRecord)$~');
    }

    /** @param Stmt\ClassLike|Stmt\ClassMethod|Node\Param|Stmt\Property $node */
    public static function hasAttribute(Node $node, string $pattern): bool
    {
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (preg_match($pattern, $attribute->name->toString()) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The method of a class, or the one it inherits from a class of the project, or gets from a trait there. @return array{Stmt\ClassMethod, string}|null with the class that has it */
    public function findMethod(string $class, string $method): ?array
    {
        for ($at = $this->find($class), $depth = 0; $at !== null && $depth < 20; $depth++) {
            $found = $at['node']->getMethod($method);
            if ($found !== null) {
                return [$found, $at['name']];
            }
            foreach ($at['node']->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $found = $this->find($trait->toString())['node'] ?? null;
                    if ($found?->getMethod($method) !== null) {
                        return [$found->getMethod($method), $trait->toString()];
                    }
                }
            }
            $at = $at['node'] instanceof Stmt\Class_ && $at['node']->extends !== null ? $this->find($at['node']->extends->toString()) : null;
        }
        return null;
    }

    /** @return list<string> the columns that the migrations of Laravel give the table of a model, without the key and the times */
    public function getMigrated(string $model): array
    {
        $this->migrated ??= $this->readMigrations();
        $given = $this->getDefault($model, 'table');
        $short = substr($model, (int) strrpos("\\{$model}", '\\'));
        $table = $given instanceof Node\Scalar\String_ ? $given->value : English::pluralize(strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short)));
        return array_map(strval(...), array_keys($this->migrated[$table] ?? []));
    }

    public function hasMigrated(string $table): bool
    {
        $this->migrated ??= $this->readMigrations();
        return isset($this->migrated[$table]);
    }

    private function getDefault(string $class, string $name): ?Node\Expr
    {
        foreach ($this->find($class)['node']?->getProperties() ?? [] as $property) {
            if ($property->props[0]->name->toString() === $name) {
                return $property->props[0]->default;
            }
        }
        return null;
    }

    /** @return array<string, array<string, true>> columns by table */
    private function readMigrations(): array
    {
        $tables = [];
        $finder = new NodeFinder();
        $parser = (new ParserFactory())->createForHostVersion();
        foreach (Glob::any("{$this->root}/database/migrations/*.php", "{$this->root}/database/migrations/*/*.php") as $file) {
            try {
                $nodes = $parser->parse((string) file_get_contents($file)) ?? [];
            } catch (Error) {
                continue;
            }
            $isUp = static fn (Node $node): bool => $node instanceof Stmt\ClassMethod && $node->name->toString() === 'up';
            foreach ($finder->find($finder->find($nodes, $isUp), static fn (Node $node) => $node instanceof Node\Expr\StaticCall && $node->name instanceof Node\Identifier && in_array($node->name->name, ['create', 'table'], true)) as $change) {
                $table = $change->args[0]->value ?? null;
                foreach ($table instanceof Node\Scalar\String_ ? $finder->findInstanceOf(array_slice($change->args, 1), Node\Expr\MethodCall::class) : [] as $call) {
                    $name = $call->name instanceof Node\Identifier ? $call->name->name : '';
                    $first = ($call->args[0] ?? null) instanceof Node\Arg ? $call->args[0]->value : null;
                    if (!$call->var instanceof Node\Expr\Variable || !$first instanceof Node\Scalar\String_) {
                        continue;
                    }
                    if ($name === 'dropColumn') {
                        unset($tables[$table->value][$first->value]);
                    } elseif (preg_match('/^(id|increments|bigIncrements|index|unique|primary|foreign|fullText|drop.*|rename.*|comment|engine)$/', $name) !== 1) {
                        foreach (str_ends_with(strtolower($name), 'morphs') ? ["{$first->value}_type", "{$first->value}_id"] : [$first->value] as $column) {
                            $tables[$table->value][$column] = true;
                        }
                    }
                }
            }
        }
        return $tables;
    }

    /** @return array{string, bool}|null the record that a property of a record leads to, and whether it is the record that this one refers to */
    public function getRelated(string $record, string $property): ?array
    {
        $type = $this->getPropertyTypes($record)[$property] ?? null;
        if ($type !== null && $this->isRecord($type)) {
            return [$type, true];
        }
        foreach ($this->isEntity($record) ? $this->find($record)['node']->getProperties() : [] as $one) {
            foreach ($one->props[0]->name->toString() === $property && self::hasAttribute($one, '~\\\\(OneToMany|ManyToMany)$~') ? $one->attrGroups : [] as $group) {
                foreach ($group->attrs as $attribute) {
                    foreach ($attribute->args as $index => $arg) {
                        // The rows of an order, which refer to it.
                        if (($arg->name?->toString() ?? ($index === 0 ? 'targetEntity' : '')) === 'targetEntity' && $arg->value instanceof Node\Expr\ClassConstFetch && $arg->value->class instanceof Node\Name && $this->isRecord($arg->value->class->toString())) {
                            return [$arg->value->class->toString(), false];
                        }
                    }
                }
            }
        }
        $method = $type === null && $this->isModel($record) ? $this->findMethod($record, $property)[0] ?? null : null;
        $call = $method === null ? null : (new NodeFinder())->findFirst($method->stmts ?? [], static fn (Node $node) => $node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier
            && in_array($node->name->name, ['belongsTo', 'hasOne', 'hasMany', 'belongsToMany', 'morphOne', 'morphMany', 'hasOneThrough', 'hasManyThrough'], true));
        $first = $call instanceof Node\Expr\MethodCall ? ($call->args[0] ?? null) : null;
        $class = $first instanceof Node\Arg && $first->value instanceof Node\Expr\ClassConstFetch && $first->value->class instanceof Node\Name ? $first->value->class->toString() : null;
        return $class !== null && $this->isRecord($class) ? [$class, $call->name->name === 'belongsTo'] : null;
    }

    /** The entity that a repository of Doctrine is for, which it says to its parent. */
    public function getEntityOf(string $repository): ?string
    {
        $constructor = $this->findMethod($repository, '__construct')[0] ?? null;
        $given = $constructor === null || !$this->isA($repository, '~^Doctrine\\\\.*EntityRepository$~') ? null : (new NodeFinder())->findFirst($constructor->stmts ?? [], static fn (Node $node) => $node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name);
        return $given instanceof Node\Expr\ClassConstFetch && $this->isRecord($given->class->toString()) ? $given->class->toString() : null;
    }

    /** @return array<string, string> the class of each property, by its declared type */
    public function getPropertyTypes(string $class): array
    {
        $types = [];
        for ($at = $this->find($class), $depth = 0; $at !== null && $depth < 20; $depth++) {
            foreach ($at['node']->getProperties() as $property) {
                foreach ($property->props as $one) {
                    $types[$one->name->toString()] ??= self::nameOf($property->type);
                }
            }
            foreach ($at['node']->getMethod('__construct')?->params ?? [] as $param) {
                if ($param->flags !== 0 && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $types[$param->var->name] ??= self::nameOf($param->type);
                }
            }
            $at = $at['node'] instanceof Stmt\Class_ && $at['node']->extends !== null ? $this->find($at['node']->extends->toString()) : null;
        }
        return array_filter($types);
    }

    /** Whether Doctrine calls a method, with what it is about to write. */
    public static function isListener(Stmt\ClassMethod $method): bool
    {
        foreach ($method->params as $param) {
            if (str_ends_with(self::nameOf($param->type) ?? '', 'EventArgs')) {
                return true;
            }
        }
        return false;
    }

    /** The class that a type names, if it names one. */
    public static function nameOf(?Node $type): ?string
    {
        $type = $type instanceof Node\NullableType ? $type->type : $type;
        if ($type instanceof Node\UnionType) {
            $names = array_values(array_filter($type->types, static fn (Node $one) => $one instanceof Node\Name));
            $type = count($names) === 1 ? $names[0] : null;
        }
        return $type instanceof Node\Name ? $type->toString() : null;
    }
}
