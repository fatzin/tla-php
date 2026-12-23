<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Error;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use TlaPhp\Php\Run\AttributeRules;
use TlaPhp\Php\Run\HostObjects;

/**
 * Reads classes and enums from PHP files, without running them. A class of
 * another file is looked for where Composer's PSR-4 rules put it, and beside
 * the file that names it.
 */
final class SourceReader
{
    private const string ATTRIBUTES = 'TlaPhp\\Php\\Attribute\\';
    private const array ATTRIBUTE_NAMES = ['Invariant', 'Constraint', 'Ignore', 'Range', 'Values', 'Eventually', 'Fair', 'Always', 'View', 'Refines', 'Symmetric'];

    /** @var array<string, array{classes: array<string, Stmt\ClassLike>, functions: array<string, true>, names: \Closure(string): string}> by path */
    private array $files = [];
    /** @var array<string, ClassInfo> by lowercase name */
    private array $classes = [];
    /** @var list<string> things the user should know, that do not stop the translation */
    public array $notes = [];

    /**
     * The class to translate: the only one of the file, the only one with
     * TLA-PHP attributes, or the one called `$name`.
     */
    public function readMain(string $file, ?string $name = null): ClassInfo
    {
        $classes = array_filter($this->load($file)['classes'], static fn (Stmt\ClassLike $node) => $node instanceof Stmt\Class_);
        if ($name !== null) {
            $wanted = strtolower(ltrim($name, '\\'));
            $classes = array_filter($classes, static fn (string $full) => strtolower($full) === $wanted
                || str_ends_with(strtolower($full), '\\' . $wanted), ARRAY_FILTER_USE_KEY);
        } elseif (count($classes) > 1) {
            $marked = array_filter($classes, fn (Stmt\ClassLike $node) => array_filter(
                $node->getMethods(),
                fn (Stmt\ClassMethod $method) => $this->readAttributes($method->attrGroups, $file, '', false) !== [],
            ) !== []);
            $classes = $marked === [] ? $classes : $marked;
        }
        if ($classes === []) {
            throw new PhpSourceError($name === null ? 'This file declares no class' : "This file does not declare the class {$name}", $file, 1);
        }
        if (count($classes) > 1) {
            throw new PhpSourceError('This file declares several classes; choose one with --class: ' . implode(', ', array_keys($classes)), $file, 1);
        }
        $full = (string) array_key_first($classes);
        return $this->classes[strtolower($full)] ??= $this->readClass($full, $classes[$full], $file);
    }

    /** The class or enum with a full name, as code in `$from` would find it, or null. */
    public function find(string $name, string $from): ?ClassInfo
    {
        $name = ltrim($name, '\\');
        $key = strtolower($name);
        if (isset($this->classes[$key])) {
            return $this->classes[$key];
        }
        foreach ([$from, ...$this->getCandidates($name, $from)] as $file) {
            if (!is_file($file)) {
                continue;
            }
            foreach ($this->load($file)['classes'] as $full => $node) {
                if (strtolower($full) === $key) {
                    return $this->classes[$key] = $this->readClass($full, $node, $file);
                }
            }
        }
        return null;
    }

    /** The full name of a class that a comment in a file names. */
    public function resolveName(string $name, string $file): string
    {
        return ltrim($name[0] === '\\' ? $name : ($this->load($file)['names'])($name), '\\');
    }

    /** Whether one class is another or extends it. Unknown classes extend nothing. */
    public function isA(string $class, string $wanted, string $from): bool
    {
        for ($at = ltrim($class, '\\'); $at !== null; $at = $parent) {
            if (strcasecmp($at, ltrim($wanted, '\\')) === 0) {
                return true;
            }
            // Only classes of PHP itself are asked for; those of the project are read.
            $isInternal = (class_exists($at, false) || interface_exists($at, false)) && (new \ReflectionClass($at))->isInternal();
            if ($isInternal) {
                return is_a($at, ltrim($wanted, '\\'), true);
            }
            $parent = $this->find($at, $from)?->parent;
        }
        return false;
    }

    public function declaresFunction(string $name, string $file): bool
    {
        return isset($this->load($file)['functions'][strtolower($name)]);
    }

    /** @return list<string> */
    private function getCandidates(string $name, string $from): array
    {
        $files = [];
        $relative = str_replace('\\', '/', $name) . '.php';
        for ($directory = dirname((string) realpath($from)); ; $directory = dirname($directory)) {
            $composer = json_decode((string) @file_get_contents("{$directory}/composer.json"), true);
            if (is_array($composer)) {
                foreach (['autoload', 'autoload-dev'] as $section) {
                    foreach ((array) ($composer[$section]['psr-4'] ?? []) as $prefix => $roots) {
                        if (str_starts_with($name, (string) $prefix)) {
                            foreach ((array) $roots as $root) {
                                $files[] = "{$directory}/" . rtrim((string) $root, '/') . '/' . substr($relative, strlen((string) $prefix));
                            }
                        }
                    }
                }
                break;
            }
            if (dirname($directory) === $directory) {
                break;
            }
        }
        $files[] = dirname($from) . '/' . basename($relative);
        return $files;
    }

    /** @return array{classes: array<string, Stmt\ClassLike>, functions: array<string, true>, names: \Closure(string): string} */
    private function load(string $file): array
    {
        if (isset($this->files[$file])) {
            return $this->files[$file];
        }
        $source = @file_get_contents($file);
        if ($source === false) {
            throw new PhpSourceError('Cannot read this file', $file, 1);
        }
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
            $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);
        } catch (Error $error) {
            throw new PhpSourceError($error->getRawMessage(), $file, max(1, $error->getStartLine()), 150);
        }
        $finder = new NodeFinder();
        $classes = [];
        foreach ($finder->findInstanceOf($statements, Stmt\ClassLike::class) as $class) {
            if ($class->namespacedName !== null) {
                $classes[$class->namespacedName->toString()] = $class;
            }
        }
        $functions = [];
        foreach ($finder->findInstanceOf($statements, Stmt\Function_::class) as $function) {
            $functions[strtolower($function->name->toString())] = true;
        }
        return $this->files[$file] = ['classes' => $classes, 'functions' => $functions, 'names' => self::readNames($statements)];
    }

    /**
     * How the file resolves class names, for the names in PHPDoc.
     *
     * @param array<Node> $statements
     * @return \Closure(string): string
     */
    private static function readNames(array $statements): \Closure
    {
        $namespace = '';
        $aliases = [];
        foreach ((new NodeFinder())->find($statements, static fn (Node $node) => $node instanceof Stmt\Namespace_ || $node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $namespace = $node->name === null ? '' : $node->name->toString() . '\\';
                continue;
            }
            $prefix = $node instanceof Stmt\GroupUse ? $node->prefix->toString() . '\\' : '';
            foreach ($node->uses as $use) {
                $aliases[strtolower($use->getAlias()->toString())] = $prefix . $use->name->toString();
            }
        }
        return static function (string $name) use ($namespace, $aliases): string {
            if ($name[0] === '\\') {
                return substr($name, 1);
            }
            $parts = explode('\\', $name, 2);
            $alias = $aliases[strtolower($parts[0])] ?? null;
            return $alias === null ? $namespace . $name : $alias . (isset($parts[1]) ? '\\' . $parts[1] : '');
        };
    }

    private function readClass(string $name, Stmt\ClassLike $node, string $file): ClassInfo
    {
        $class = new ClassInfo($name, $node->name?->toString() ?? $name, $file, $node->getStartLine(), $node instanceof Stmt\Enum_);
        if (isset($this->readAttributes($node->attrGroups, $file, $name)['Symmetric'])) {
            throw new PhpSourceError("#[Symmetric] on {$class->shortName} needs its code to be run", $file, $node->getStartLine());
        }
        // Known before its members are read, which may name it.
        $this->classes[strtolower($name)] = $class;
        if (!$node instanceof Stmt\Class_ && !$node instanceof Stmt\Enum_) {
            foreach ($node->getConstants() as $constants) {
                foreach ($constants->consts as $constant) {
                    $class->constants[$constant->name->toString()] = $constant->value;
                }
            }
            return $class;
        }
        if ($node instanceof Stmt\Class_ && $node->extends !== null) {
            $class->parent = $node->extends->toString();
            $class->errors[] = new PhpSourceError("{$class->shortName} extends {$node->extends}: inheritance is not supported, because the parent's state and methods would be missing", $file, $node->extends->getStartLine());
        }
        if ($node instanceof Stmt\Class_ && $node->isAbstract()) {
            $class->errors[] = new PhpSourceError("{$class->shortName} is abstract, so it has no objects to check", $file, $node->getStartLine());
        }
        // Constants and cases first: types and defaults may name them.
        foreach ($node->stmts as $statement) {
            if ($statement instanceof Stmt\EnumCase) {
                $class->cases[$statement->name->toString()] = $statement->expr;
            } elseif ($statement instanceof Stmt\ClassConst) {
                foreach ($statement->consts as $constant) {
                    $class->constants[$constant->name->toString()] = $constant->value;
                }
            }
        }
        foreach ($node->stmts as $statement) {
            try {
                if ($statement instanceof Stmt\TraitUse) {
                    throw new PhpSourceError('Traits are not supported', $file, $statement->getStartLine());
                } elseif ($statement instanceof Stmt\Property) {
                    $this->readProperty($class, $statement);
                } elseif ($statement instanceof Stmt\ClassMethod) {
                    $this->readMethod($class, $statement);
                }
            } catch (PhpSourceError $error) {
                $class->errors[] = $error;
            }
        }
        return $class;
    }

    private function readProperty(ClassInfo $class, Stmt\Property $node): void
    {
        $name = $node->props[0]->name->toString();
        if ($node->isStatic()) {
            throw new PhpSourceError("The static property \${$name} is not supported: it is shared by every object", $class->file, $node->getStartLine());
        }
        if ($node->hooks !== []) {
            throw new PhpSourceError("Property hooks are not supported (\${$name})", $class->file, $node->getStartLine());
        }
        $isReadonly = $node->isReadonly() || $this->isReadonlyClass($class);
        foreach ($node->props as $property) {
            $name = $property->name->toString();
            $doc = DocTypeParser::findTag($node->getDocComment()?->getText(), 'var');
            $class->properties[$name] = new PropertyInfo(
                $name,
                self::requireElements($this->readType($node->type, $doc, $class, "property \${$name}", $property->getStartLine()), "property \${$name}", '@var', $class, $property->getStartLine()),
                $property->default,
                $isReadonly,
                $node->isPublic() && !$isReadonly && ($node->flags & (Modifiers::PRIVATE_SET | Modifiers::PROTECTED_SET)) === 0,
                $property->getStartLine(),
            );
        }
    }

    private function isReadonlyClass(ClassInfo $class): bool
    {
        $node = $this->files[$class->file]['classes'][$class->name] ?? null;
        return $node instanceof Stmt\Class_ && $node->isReadonly();
    }

    private function readMethod(ClassInfo $class, Stmt\ClassMethod $node): void
    {
        $name = $node->name->toString();
        if (in_array(strtolower($name), ['__get', '__set', '__isset', '__unset', '__call', '__callstatic', '__clone', '__destruct', '__wakeup', '__unserialize'], true)) {
            throw new PhpSourceError("{$class->shortName}::{$name}() is not supported: PHP calls it in places the translation does not see", $class->file, $node->getStartLine());
        }
        $isConstructor = strtolower($name) === '__construct';
        $method = new MethodInfo(
            $class,
            $name,
            $node,
            $this->readAttributes($node->attrGroups, $class->file, $class->name),
            fn () => $this->readParameters($class, $node),
            fn () => $node->returnType === null || ($node->returnType instanceof Node\Name && in_array($node->returnType->toLowerString(), ['static', 'self'], true) && !$class->isEnum)
                ? null
                : self::requireElements(
                    $this->readType($node->returnType, DocTypeParser::findTag($node->getDocComment()?->getText(), 'return'), $class, "the result of {$name}()", $node->returnType->getStartLine()),
                    "the result of {$name}()",
                    '@return',
                    $class,
                    $node->returnType->getStartLine(),
                ),
        );
        $class->methods[strtolower($name)] = $method;
        if (!$isConstructor) {
            return;
        }
        foreach ($method->getParameters() as $index => $parameter) {
            $flags = $node->params[$index]->flags;
            if ($parameter->isPromoted) {
                $isReadonly = ($flags & Modifiers::READONLY) !== 0 || $this->isReadonlyClass($class);
                $isPublic = ($flags & (Modifiers::PRIVATE | Modifiers::PROTECTED)) === 0;
                $class->properties[$parameter->name] = new PropertyInfo(
                    $parameter->name,
                    $parameter->type,
                    null,
                    $isReadonly,
                    $isPublic && !$isReadonly && ($flags & (Modifiers::PRIVATE_SET | Modifiers::PROTECTED_SET)) === 0,
                    $parameter->line,
                );
            }
        }
    }

    /** @return list<ParameterInfo> */
    private function readParameters(ClassInfo $class, Stmt\ClassMethod $node): array
    {
        $parameters = [];
        foreach ($node->params as $parameter) {
            $name = $parameter->var instanceof Expr\Variable && is_string($parameter->var->name) ? $parameter->var->name : '';
            $line = $parameter->getStartLine();
            if ($parameter->byRef || $parameter->variadic) {
                throw new PhpSourceError(($parameter->byRef ? 'Reference' : 'Variadic') . " parameters are not supported (\${$name})", $class->file, $line);
            }
            if ($parameter->hooks !== []) {
                throw new PhpSourceError("Property hooks are not supported (\${$name})", $class->file, $line);
            }
            $doc = DocTypeParser::findTag($parameter->getDocComment()?->getText(), 'var')
                ?? DocTypeParser::findTag($node->getDocComment()?->getText(), 'param', $name);
            $attributes = $this->readAttributes($parameter->attrGroups, $class->file, $class->name);
            $range = $attributes['Range'] ?? null;
            if ($range !== null) {
                $range = [$range['min'] ?? $range[0] ?? null, $range['max'] ?? $range[1] ?? null];
                if ($range[0] === null || $range[1] === null) {
                    throw new PhpSourceError('#[Range] needs a minimum and a maximum', $class->file, $line);
                }
            }
            $parameters[] = new ParameterInfo(
                $name,
                self::requireElements($this->readType($parameter->type, $doc, $class, "parameter \${$name}", $line, $parameter->default instanceof Expr\ConstFetch && $parameter->default->name->toLowerString() === 'null'), "parameter \${$name}", '@param', $class, $line),
                $parameter->default,
                $line,
                $range,
                isset($attributes['Values']) ? array_values($attributes['Values']) : null,
                $parameter->flags !== 0,
            );
        }
        return $parameters;
    }

    /**
     * The type of a declaration, made precise by its PHPDoc. PHP enforces the
     * native type only, so that one decides what the value is.
     */
    private function readType(?Node $native, ?string $doc, ClassInfo $class, string $subject, int $line, bool $nullable = false): Type
    {
        if ($native === null) {
            throw new PhpSourceError("Declare the native type of {$subject}: the translation needs to know what it holds", $class->file, $line);
        }
        $type = $this->readNativeType($native, $class, $subject, $line);
        $type = $type->withNullable($type->nullable || $nullable);
        if ($doc === null) {
            return $type;
        }
        $names = $this->load($class->file)['names'];
        $described = DocTypeParser::parse($doc, function (string $name) use ($names, $class): ?ClassInfo {
            $found = strtolower($name) === 'self' ? $class : $this->find($names($name), $class->file);
            return $found !== null && $found->isEnum ? $found : null;
        });
        if ($described !== null && $type->kind === Kind::UnknownArray && $described->isArray()) {
            return $described->withNullable($type->nullable);
        }
        if ($described !== null && $type->kind === $described->kind && $type->enum === $described->enum) {
            return $described->withNullable($type->nullable);
        }
        if ($type->kind !== Kind::UnknownArray) {
            $text = trim((string) strtok($doc, "\n"));
            $this->notes[] = "{$class->file}:{$line}: the PHPDoc type of {$subject} is not used, only its native type: {$text}";
        }
        return $type;
    }

    private static function requireElements(Type $type, string $subject, string $tag, ClassInfo $class, int $line): Type
    {
        return $type->kind !== Kind::UnknownArray ? $type : throw new PhpSourceError(
            "The translation needs to know what the array in {$subject} holds: add `{$tag}` with list<T> or array<K, V> to its PHPDoc",
            $class->file,
            $line,
        );
    }

    private function readNativeType(Node $node, ClassInfo $class, string $subject, int $line): Type
    {
        if ($node instanceof Node\NullableType) {
            return $this->readNativeType($node->type, $class, $subject, $line)->withNullable(true);
        }
        if ($node instanceof Node\UnionType && count($node->types) === 2) {
            foreach ([0, 1] as $index) {
                if ($node->types[$index] instanceof Node\Identifier && $node->types[$index]->toLowerString() === 'null') {
                    return $this->readNativeType($node->types[1 - $index], $class, $subject, $line)->withNullable(true);
                }
            }
        }
        if ($node instanceof Node\Identifier) {
            $kind = match ($node->toLowerString()) {
                'int' => Kind::Int,
                'bool' => Kind::Bool,
                'string' => Kind::String,
                'array' => Kind::UnknownArray,
                'void', 'null', 'never' => Kind::Null,
                default => null,
            };
            if ($kind !== null) {
                return Type::of($kind);
            }
        }
        if ($node instanceof Node\Name) {
            $found = $node->toLowerString() === 'self' ? $class : $this->find($node->toString(), $class->file);
            if ($found !== null && $found->isEnum) {
                return Type::enum($found);
            }
            if ($found === null && strcasecmp($node->toString(), HostObjects::NUMBER) === 0) {
                throw new PhpSourceError("The type {$node} of {$subject} is not translated: a translation has whole numbers only, and never rounds", $class->file, $line);
            }
            throw new PhpSourceError("The type {$node} of {$subject} is not translated: of all classes, only enums are"
                . ($found === null ? ', and this one was not found' : ''), $class->file, $line);
        }
        $text = $node instanceof Node\Identifier ? $node->toString() : (new \PhpParser\PrettyPrinter\Standard())->prettyPrint([$node]);
        throw new PhpSourceError("The type {$text} of {$subject} is not supported; use int, bool, string, an enum or an array, nullable or not", $class->file, $line);
    }

    /**
     * @param array<Node\AttributeGroup> $groups
     * @param string $owner the full name of the class, or nothing when the attributes are only looked for
     * @return array<string, array<int|string, Expr>>
     */
    private function readAttributes(array $groups, string $file, string $owner, bool $withNotes = true): array
    {
        $attributes = [];
        foreach ($groups as $group) {
            if ($withNotes) {
                AttributeRules::needImport($group, $owner, $file, fn (string $name) => $this->find($name, $file) !== null);
            }
            foreach ($group->attrs as $attribute) {
                $name = $attribute->name->toString();
                $short = $attribute->name->getLast();
                if (!in_array($short, self::ATTRIBUTE_NAMES, true)) {
                    continue;
                }
                if ($name !== self::ATTRIBUTES . $short) {
                    if ($withNotes) {
                        $this->notes[] = "{$file}:{$attribute->getStartLine()}: #[{$short}] is {$name}, not TLA-PHP's; import " . self::ATTRIBUTES . "{$short} if it should be";
                    }
                    continue;
                }
                $arguments = [];
                foreach ($attribute->args as $argument) {
                    if ($argument->name === null) {
                        $arguments[] = $argument->value;
                    } else {
                        $arguments[$argument->name->toString()] = $argument->value;
                    }
                }
                $attributes[$short] = $arguments;
            }
        }
        return $attributes;
    }
}
