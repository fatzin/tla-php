<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\BuilderHelpers;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * What the classes in stubs/reflection.php ask about the interpreted program.
 *
 * A target is what one of them stands for: ['class', name], ['method', class, name], ['function', name], ['closure', closure],
 * ['property', class, name], ['constant', class, name], ['global', name of a constant], ['hook', class, property, name] or ['param', target of the function, position].
 */
final class Reflector
{
    private const string BUILT_IN = ' int float string bool true false null void never mixed array iterable object callable static ';
    /** The order in which PHP writes the types of a union, after its classes. */
    private const array ORDER = ['static', 'array', 'string', 'int', 'float', 'iterable', 'object', 'callable', 'bool', 'false', 'true', 'void', 'never', 'null'];

    /** @var array<string, array<string, mixed>|null> what does not change while the program runs */
    private array $known = [];

    public readonly ReflectionText $text;

    private readonly DocComments $docs;
    private readonly RunningCode $running;
    private readonly Extensions $extensions;

    public function __construct(private readonly Interpreter $interpreter)
    {
        $this->text = new ReflectionText($interpreter, $this);
        $this->docs = new DocComments($interpreter->program);
        $this->running = new RunningCode($interpreter);
        $this->extensions = new Extensions($interpreter);
    }

    private function findDoc(string $file, Node $node, ?Node $statement = null): string|false
    {
        return ($this->interpreter->isCommandLine ? $this->docs->find($file, $node, $statement) : ($statement ?? $node)->getDocComment()?->getText()) ?? false;
    }

    /** The comment of a property, which may be one of a trait. */
    private function findPropertyDoc(ClassDef $class, string $name): string|false|null
    {
        foreach ($class->node->stmts as $statement) {
            foreach ($statement instanceof Stmt\Property ? $statement->props : [] as $one) {
                if ($one->name->toString() === $name) {
                    return $this->findDoc($class->file, $one, $statement);
                }
            }
            foreach ($statement instanceof Stmt\ClassMethod && $statement->name->toLowerString() === '__construct' ? $statement->params : [] as $one) {
                if (($one->flags !== 0 || $one->hooks !== []) && $one->var instanceof Expr\Variable && $one->var->name === $name) {
                    return $this->findDoc($class->file, $one);
                }
            }
        }
        foreach ($class->node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $found = $this->findPropertyDoc($this->interpreter->need($trait->toString()), $name);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /** @return array<string, mixed> what a closure took with it: what is in `use`, or what an arrow function reads of the function around it */
    private function getUsed(Lambda $closure): array
    {
        $node = $closure->function->node;
        if ($node instanceof Expr\Closure) {
            $names = array_map(static fn (Node\ClosureUse $use) => $use->var->name, $node->uses);
        } elseif ($node instanceof Expr\ArrowFunction) {
            $own = array_map(static fn (Node\Param $param) => $param->var instanceof Expr\Variable ? $param->var->name : null, $node->params);
            $read = array_map(static fn (Node $variable) => $variable instanceof Expr\Variable ? $variable->name : null, (new \PhpParser\NodeFinder())->findInstanceOf($node->expr, Expr\Variable::class));
            $names = array_filter(array_unique($read), static fn (mixed $name) => is_string($name) && $name !== 'this' && !in_array($name, $own, true));
        } else {
            return [];
        }
        return array_intersect_key($closure->bound, array_flip($names));
    }

    /** The classes with methods that answerAtOnce() knows. */
    public const array QUICK = ['ReflectionClass' => true, 'ReflectionMethod' => true];

    /**
     * What some methods of reflection.php give, without running them: an application asks these thousands of times when it starts.
     *
     * @param array<int|string, mixed> $args
     * @return array{mixed}|null null where the method itself has to answer
     */
    public function answerAtOnce(Obj $object, string $method, array $args): ?array
    {
        $isMethod = $object->class === 'ReflectionMethod';
        if ($method === 'getAttributes') {
            if ($args !== [] && (!is_string($args[0] ?? null) || count($args) > 1)) {
                return null;
            }
            $names = $this->answer('attributes', [$isMethod ? $object->props['target_'] : ['class', $object->props['name']]]);
            if ($args !== []) {
                $wanted = $args[0];
                $names = array_filter($names, static fn (string $name) => strcasecmp($name, $wanted) === 0);
            }
            return $names === [] ? [[]] : null;
        }
        if ($args !== []) {
            return null;
        }
        if ($method === 'getName') {
            return [$object->props['name']];
        }
        if ($isMethod) {
            return $method === 'isStatic' ? [$object->props['about_']['isStatic']] : null;
        }
        if ($method === 'getParentClass') {
            $parent = $this->answer('class', [$object->props['name']])['parent'];
            return [$parent === null ? false : $this->makeClass($parent)];
        }
        if ($method === 'getTraits') {
            $traits = $this->answer('class', [$object->props['name']])['traits'];
            return [array_combine($traits, array_map($this->makeClass(...), $traits))];
        }
        return null;
    }

    /** @param array<int|string, mixed> $args of the constructor of ReflectionClass */
    public function makeAtOnce(array $args): ?Obj
    {
        if (count($args) !== 1 || !isset($args[0])) {
            return null;
        }
        if (is_string($args[0])) {
            $class = $this->interpreter->program->find($args[0]);
            return $class === null ? null : $this->makeClass($class->name);
        }
        return $args[0] instanceof Obj ? $this->makeClass($args[0]->class, $args[0]) : null;
    }

    private function makeClass(string $name, ?Obj $of = null): Obj
    {
        $made = $this->interpreter->allocate($this->interpreter->need('ReflectionClass'));
        [$made->props['name'], $made->props['object_']] = [$name, $of];
        return $made;
    }

    /** @param list<mixed> $args */
    public function answer(string $question, array $args): mixed
    {
        return match ($question) {
            'name' => $this->interpreter->need($args[0])->name,
            'reference' => \ReflectionReference::fromArrayElement($args[0], $args[1])?->getId(),
            'file' => self::isInternal($class = $this->interpreter->need($args[0])) ? false : Interpreter::showFile($class->file),
            'class' => $this->known["class {$args[0]}"] ??= $this->describeClass($this->interpreter->need($args[0])),
            'function' => $args[0][0] === 'method' ? $this->known["{$args[0][1]}::{$args[0][2]}"] ??= $this->describeFunction($args[0]) : $this->describeFunction($args[0]),
            'property' => $this->known["{$args[0]}::\${$args[1]}"] ??= $this->describeProperty($args[0], $args[1]),
            'constant' => $this->describeConstant($args[0], $args[1]),
            'default' => $this->getDefault($args[0], $args[1]),
            'methods' => $this->makeMethods($args[0], $args[1]),
            'attributes' => $args[0][0] === 'method' ? $this->known["attributes {$args[0][1]}::{$args[0][2]}"] ??= $this->nameAttributes($args[0]) : $this->nameAttributes($args[0]),
            'attribute_arguments' => $this->readArguments($args[0], $args[1]),
            'attribute' => $this->makeAttribute($args[0], $args[1]),
            'attribute_text' => $this->writeAttribute($args[0], $args[1]),
            'text' => $this->write($args[0], $args[1] ?? null),
            'global' => $this->describeGlobal($args[0]),
            'global_value' => $this->interpreter->readConstant($args[0]),
            'extension' => self::isInternal($this->interpreter->need($args[0])) && (class_exists($args[0], false) || interface_exists($args[0], false)) ? (new \ReflectionClass($args[0]))->getExtensionName() : false,
            'is_deprecated' => $this->isDeprecated($args[0]),
            'prototype' => $this->findPrototype($this->interpreter->need($args[0]), $args[1])?->name,
            'get' => $this->interpreter->getProperty($args[0], $args[1], $this->scopeOf($this->interpreter->need($args[2]))),
            'set' => $this->interpreter->setProperty($args[0], $args[1], $args[2], $this->scopeOf($this->interpreter->need($args[3]))),
            'is_initialized' => $this->isInitialized(...$args),
            'static' => $this->interpreter->getStatic($this->interpreter->need($args[0]), $args[1]),
            // PHP itself makes these calls, and does so without strict types.
            'call' => $this->call(...$args),
            'weakly' => $this->interpreter->callWeakly(fn () => $this->interpreter->callValue($args[0], $args[1])),
            'closure' => $this->close(...$args),
            'this' => $args[0]->object,
            'scope' => $args[0]->scope?->name,
            'called' => $args[0]->static ?? $args[0]->scope?->name,
            'used' => $this->getUsed($args[0]),
            'statics' => $this->getStatics($args[0]),
            'set_static' => $this->interpreter->setStatic($this->interpreter->need($args[0]), $args[1], $args[2], !$this->interpreter->isCommandLine),
            'is_static_set' => $this->interpreter->hasStatic($this->interpreter->need($args[0]), $args[1]),
            'default_property' => $this->getDefaultOfProperty($this->interpreter->need($args[0]), $args[1]),
            'get_raw' => $this->readRaw(...$args),
            'generator' => $this->running->describeGenerator($args[0], $args[1], $args[2] ?? 0),
            'fiber' => $this->running->describeFiber($args[0], $args[1], $args[2] ?? 0),
            'of_extension' => $this->extensions->describe($args[0], $args[1]),
            'has_zend_extension' => in_array($args[0], get_loaded_extensions(true), true),
            'kind' => $this->describeKind(...$args),
            'is_method' => $this->isMethod($args[0]),
            'set_raw' => $this->writeRaw(...$args),
            'type_of' => Types::nameOf($args[0]),
            'call_hook' => $this->callHook(...$args),
            'defaults' => $this->listDefaults($this->interpreter->need($args[0])),
            'aliases' => self::listAliases($this->interpreter->need($args[0]), $this->interpreter->need(...)),
            'constant_name' => $this->nameConstant($args[0], $args[1]),
            default => throw new \LogicException("Reflection does not ask for {$question}"),
        };
    }

    /**
     * What getMethods() gives. A framework looks through all methods of a class each time it starts, which took a third
     * of the time of a scenario when each of them was made by the constructor of its stand-in.
     *
     * @return list<Obj>
     */
    private function makeMethods(string $class, ?int $filter): array
    {
        $made = [];
        $reflection = $this->interpreter->need('ReflectionMethod');
        foreach ($this->answer('class', [$class])['methods'] as [, $name]) {
            $about = $this->answer('function', [['method', $class, $name]]) ?? throw new \LogicException("{$class}::{$name}() is listed and not there");
            if ($about['visibility'] === 'private' && $about['class'] !== $class) {
                continue;
            }
            $modifiers = ['public' => 1, 'protected' => 2, 'private' => 4][$about['visibility']] | ($about['isStatic'] ? 16 : 0) | ($about['isAbstract'] ? 64 : 0) | ($about['isFinal'] ? 32 : 0);
            if ($filter === null || ($modifiers & $filter) !== 0) {
                $made[] = $method = $this->interpreter->allocate($reflection);
                foreach (['name' => $about['name'], 'class' => $about['class'], 'target_' => ['method', $class, $name], 'about_' => $about] as $property => $value) {
                    $method->props[$property] = $value;
                }
            }
        }
        return $made;
    }

    /**
     * @param list<mixed> $target
     * @return list<string>
     */
    private function nameAttributes(array $target): array
    {
        return array_map(static fn (Node\Attribute $attribute) => $attribute->name->toString(), $this->listAttributes($target));
    }

    /** @return array{?string, string} what is special about the property that an object has by a name, and the class it is of */
    private function describeKind(Obj $object, string $name, string $class): array
    {
        [$def] = $this->interpreter->locate($this->interpreter->classOf($object), $name, $this->interpreter->need($class));
        return [match (true) {
            $def === null => 'dynamic',
            $def->isStatic => 'static',
            $def->hooks !== [] && Interpreter::isVirtual($def) => 'virtual',
            default => null,
        }, $def->class->name ?? $class];
    }

    private function getDefaultOfProperty(ClassDef $class, string $name): mixed
    {
        $def = $class->properties[$name];
        return $def->isStatic ? ($def->default === null ? null : $this->interpreter->evaluateConstant($def->default, $def->class)) : $this->interpreter->getDefaults($class)[$name] ?? null;
    }

    /** The value itself, and not what a hook makes of it. */
    private function readRaw(Obj $object, string $name, string $class): mixed
    {
        $of = $this->interpreter->need($class);
        [$def, $key] = $this->interpreter->locate($this->interpreter->classOf($object), $name, $of);
        if ($def === null || $def->hooks === []) {
            return $this->interpreter->getProperty($object, $name, $this->scopeOf($of));
        }
        if (Interpreter::isVirtual($def)) {
            throw $this->interpreter->error('Error', isset($def->hooks['get']) ? "Must not read from virtual property {$def->class->name}::\${$name}" : "Property {$def->class->name}::\${$name} is write-only");
        }
        $this->interpreter->wake($object, $name);
        $object = $object->instance ?? $object;
        if (array_key_exists($key, $object->props)) {
            return $object->props[$key];
        }
        if ($def->type !== null) {
            throw $this->interpreter->error('Error', "Typed property {$def->class->name}::\${$name} must not be accessed before initialization");
        }
        $this->interpreter->warn("Undefined property: {$object->class}::\${$name}");
        return null;
    }

    private function writeRaw(Obj $object, string $name, mixed $value, string $class): void
    {
        $of = $this->interpreter->need($class);
        [$def] = $this->interpreter->locate($this->interpreter->classOf($object), $name, $of);
        if ($def !== null && $def->hooks !== [] && Interpreter::isVirtual($def)) {
            throw $this->interpreter->error('Error', match (true) {
                isset($def->hooks['set']) => "Must not write to virtual property {$def->class->name}::\${$name}",
                PHP_VERSION_ID >= 80600 => "Cannot write to get-only virtual property {$def->class->name}::\${$name}",
                default => "Property {$def->class->name}::\${$name} is read-only",
            });
        }
        $this->interpreter->writeRaw($object, $name, $value, $of);
    }

    /**
     * @param list<mixed> $target
     * @param array<int|string, mixed> $args
     */
    private function callHook(array $target, Obj $object, array $args): mixed
    {
        $hook = $this->findFunction($target) ?? throw new \LogicException('It has no hook');
        return $this->interpreter->callWeakly(fn () => $this->interpreter->call($hook, $args, $object, $this->interpreter->classOf($object)));
    }

    private function scopeOf(ClassDef $class): Scope
    {
        $function = $class->getMethod('__construct') ?? new FunctionDef('', $class->node, [], null, [], $class->file, false, false, false, $class);
        return new Scope($function, null, null, $class, $class);
    }

    /** @return array{file: string|false, line: int|false, end: int|false, doc: string|false} */
    private function place(string $file, Node $node, bool $isInternal): array
    {
        return ['file' => $isInternal ? false : Interpreter::showFile($file), 'line' => $isInternal ? false : $this->findLine($file, $node), 'end' => $isInternal ? false : $node->getEndLine(), 'doc' => $isInternal ? false : $this->findDoc($file, $node)];
    }

    /** The line with the word `class` or `function`, which comes after its attributes and modifiers. */
    private function findLine(string $file, Node $node): int
    {
        $from = $node->getStartFilePos();
        $line = $node->getStartLine();
        foreach ($node instanceof Stmt\ClassLike || $node instanceof Node\FunctionLike ? ($node instanceof Stmt\ClassLike ? $node->attrGroups : $node->getAttrGroups()) : [] as $group) {
            [$from, $line] = [$group->getEndFilePos() + 1, $group->getEndLine()];
        }
        $text = $from < 0 || $node instanceof Node\PropertyHook ? null : $this->interpreter->program->getText($file);
        if ($text === null || preg_match('~\G(?:\s++|/\*.*?\*/|(?://|\#)[^\n]*+|(?!(?:class|interface|trait|enum|function|fn)\b)\w++)*+~is', $text, $match, 0, $from) !== 1) {
            return $line;
        }
        return $line + substr_count($match[0], "\n");
    }

    /** Whether it is a class of PHP, and not one of a framework that has a stand-in. */
    public static function isInternal(ClassDef $class): bool
    {
        return HostObjects::isFile($class->file) || $class->isStub && in_array(basename($class->file), ['php.php', 'spl.php', 'reflection.php', 'dates.php', 'dom.php', 'web.php', 'mysqli.php', 'files.php', 'uri.php'], true);
    }

    /** @return array<string, mixed> */
    public function describeClass(ClassDef $class): array
    {
        $node = $class->node;
        $methods = $properties = $constants = [];
        for ($at = $class; $at !== null; $at = $at->parent) {
            // Those of the class itself come first. A stand-in has some that PHP does not have, and another order.
            $known = self::isInternal($at) && (class_exists($at->name, false) || interface_exists($at->name, false)) ? array_map(static fn (\ReflectionMethod $method) => strtolower($method->name), (new \ReflectionClass($at->name))->getMethods()) : null;
            foreach ($known === null ? $class->methods : array_intersect_key(array_replace(array_flip($known), $class->methods), array_flip($known), $class->methods) as $key => $method) {
                if ($method->class === $at) {
                    $methods[$key] ??= [$at->name, $method->name];
                }
            }
            // Those of its traits come after its own.
            $own = [];
            foreach ($at->node->stmts as $statement) {
                foreach ($statement instanceof Stmt\Property ? $statement->props : ($statement instanceof Stmt\ClassMethod && $statement->name->toLowerString() === '__construct' ? $statement->params : []) as $one) {
                    $own[$one instanceof Node\Param ? ($one->var instanceof Expr\Variable ? $one->var->name : '') : $one->name->toString()] = true;
                }
            }
            foreach ([true, false] as $isOwn) {
                foreach ($class->properties as $name => $property) {
                    if ($property->class === $at && ($known === null || property_exists($at->name, $name)) && isset($own[$name]) === $isOwn && ($at === $class || $property->visibility !== 'private')) {
                        $properties[$name] ??= [$at->name, $name];
                    }
                }
            }
        }
        foreach ($class->methods as $key => $method) {
            // Those of an interface, in an abstract class or another interface.
            if ($method->class !== null && self::isInternal($method->class) && $this->interpreter->isCommandLine && !method_exists($method->class->name, $method->name) && Program::isOfPhp($method->class->name)) {
                continue;
            }
            $methods[$key] ??= [$method->class->name ?? $class->name, $method->name];
        }
        // Its own constants come first, and the cases of an enum are among them.
        foreach (self::isInternal($class) ? [] : $node->stmts as $statement) {
            if ($statement instanceof Stmt\EnumCase) {
                $constants[$statement->name->toString()] = [$class->name, $statement->name->toString()];
            }
            foreach ($statement instanceof Stmt\ClassConst ? $statement->consts : [] as $constant) {
                $constants[$constant->name->toString()] = [$class->name, $constant->name->toString()];
            }
        }
        foreach (self::isInternal($class) ? [false, true] : [true, false] as $isOwn) {
            foreach ($class->constants as $name => [, $owner, $statement]) {
                if (($owner === $class) === $isOwn && ($isOwn || !$statement->isPrivate())) {
                    $constants[$name] ??= [$owner->name, $name];
                }
            }
        }
        if ($node instanceof Stmt\Enum_) {
            foreach ($node->scalarType === null ? ['cases'] : ['cases', 'from', 'tryFrom'] as $name) {
                $methods[strtolower($name)] ??= [$class->name, $name];
            }
            $properties['name'] = [$class->name, 'name'];
            if ($node->scalarType !== null) {
                $properties['value'] = [$class->name, 'value'];
            }
        }
        $interfaces = array_values(array_map(static fn (ClassDef $one) => $one->name, $this->listInterfaces($class)));
        $traits = [];
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traits[] = $this->interpreter->need($trait->toString())->name;
            }
        }
        return $this->place($class->file, $node, self::isInternal($class)) + [
            'name' => $class->name,
            'parent' => $class->parent?->name,
            'kind' => match (true) {
                $node instanceof Stmt\Interface_ => 'interface',
                $node instanceof Stmt\Trait_ => 'trait',
                $node instanceof Stmt\Enum_ => 'enum',
                default => 'class',
            },
            'isFinal' => $class->isStub && $this->interpreter->isCommandLine && self::isInternal($class) && class_exists($class->name, false) ? (new \ReflectionClass($class->name))->isFinal() : $node instanceof Stmt\Enum_ || ($node instanceof Stmt\Class_ && $node->isFinal()),
            'isAbstract' => $node instanceof Stmt\Class_ && $node->isAbstract() || (!$node instanceof Stmt\Class_ && !$node instanceof Stmt\Enum_ && array_filter($class->methods, static fn (FunctionDef $method) => $method->body === null) !== []),
            'isReadonly' => $node instanceof Stmt\Class_ && $node->isReadonly(),
            'isAnonymous' => $node->name === null || str_contains($class->name, '@anonymous'),
            'isInternal' => self::isInternal($class),
            'backing' => $node instanceof Stmt\Enum_ && $node->scalarType !== null ? $this->describeType($node->scalarType) : null,
            'cases' => array_map(strval(...), array_keys($class->cases)),
            'interfaces' => $interfaces,
            'traits' => $traits,
            'methods' => array_values($methods),
            'properties' => array_values($properties),
            'constants' => array_values($constants),
        ];
    }

    /** @return array<string, mixed> what the properties of a class start with: the static ones first, and its own before those of its parents */
    private function listDefaults(ClassDef $class): array
    {
        $values = $this->interpreter->getDefaults($class);
        $static = $other = [];
        foreach ($this->describeClass($class)['properties'] as [, $name]) {
            $property = $class->properties[$name] ?? null;
            if ($property?->isStatic === true) {
                if ($property->default !== null || $property->type === null) {
                    $static[$name] = $property->default === null ? null : $this->interpreter->evaluateConstant($property->default, $property->class);
                }
                continue;
            }
            foreach ($property === null ? [] : $class->slots as $key => $slot) {
                if ($slot === $property && array_key_exists($key, $values)) {
                    $other[$name] = $values[$key];
                }
            }
        }
        return $static + $other;
    }

    /**
     * @param \Closure(string): ClassDef $need
     * @return array<string, string>
     */
    private static function listAliases(ClassDef $class, \Closure $need): array
    {
        $aliases = [];
        foreach ($class->node->getTraitUses() as $use) {
            foreach ($use->adaptations as $one) {
                if (!$one instanceof Stmt\TraitUseAdaptation\Alias || $one->newName === null) {
                    continue;
                }
                $trait = $one->trait?->toString();
                foreach ($trait === null ? $use->traits : [] as $name) {
                    $trait ??= $need($name->toString())->getMethod($one->method->toString()) === null ? null : $name->toString();
                }
                $aliases[$one->newName->toString()] = ($trait === null ? '' : ltrim($trait, '\\')) . "::{$one->method}";
            }
        }
        return $aliases;
    }

    /** @return array<string, ClassDef> in the order of PHP: those of the parent, those it names, and then those of each, from the last to the first */
    public function listInterfaces(ClassDef $class): array
    {
        $found = $class->parent === null ? [] : $this->listInterfaces($class->parent);
        $node = $class->node;
        $named = [];
        foreach ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_ ? $node->implements : ($node instanceof Stmt\Interface_ ? $node->extends : []) as $name) {
            $named[] = $this->interpreter->need($name->toString());
        }
        if ($class->isA('Stringable') && $class->name !== 'Stringable' && !isset($found['stringable']) && $node->getMethod('__toString') !== null) {
            $named[] = $this->interpreter->need('Stringable');
        }
        if ($node instanceof Stmt\Enum_) {
            $named[] = $this->interpreter->need('UnitEnum');
            if ($node->scalarType !== null) {
                $named[] = $this->interpreter->need('BackedEnum');
            }
        }
        foreach ($named as $one) {
            $found[strtolower($one->name)] = $one;
        }
        foreach ($named as $one) {
            $found += array_reverse($this->listInterfaces($one), true);
        }
        // One that a trait brings, such as Stringable.
        foreach (array_keys($class->ancestors) as $ancestor) {
            $other = isset($found[$ancestor]) ? null : $this->interpreter->program->find($ancestor);
            if ($other?->node instanceof Stmt\Interface_ && $other !== $class) {
                $found[strtolower($other->name)] = $other;
            }
        }
        unset($found[strtolower($class->name)]);
        return $found;
    }

    /** The class whose method this one had to follow first, or null. */
    public function findPrototype(ClassDef $class, string $name): ?ClassDef
    {
        $method = $class->getMethod($name);
        $owner = $method->class ?? null;
        if ($method === null || $owner === null || $method->visibility === 'private') {
            return null;
        }
        $found = null;
        $parent = $owner->parent?->getMethod($name);
        if ($parent?->class !== null && $parent->visibility !== 'private') {
            $found = $this->findPrototype($parent->class, $name) ?? $parent->class;
        }
        foreach ($this->listInterfaces($owner) as $interface) {
            if ($interface->getMethod($name) !== null && ($owner->parent?->isA($interface->name) !== true || $found === null)) {
                $found = $this->findPrototype($interface, $name) ?? $interface->getMethod($name)->class ?? $interface;
            }
        }
        return strtolower($name) === '__construct' && $found?->getMethod($name)?->body !== null ? null : $found;
    }

    /** What an enum has without declaring it. */
    public function findEnumMethod(string $name): \ReflectionMethod
    {
        return new \ReflectionMethod(strtolower($name) === 'cases' ? \UnitEnum::class : \BackedEnum::class, $name);
    }

    /** @param list<mixed> $target */
    public function isDeprecated(array $target): bool
    {
        $host = in_array($target[0], ['function', 'closure', 'method'], true) ? $this->findHostFunction($target) : null;
        if ($host !== null) {
            return $host->isDeprecated();
        }
        foreach ($this->listAttributes($target) as $attribute) {
            if ($attribute->name->toLowerString() === 'deprecated') {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> what a closure took with it, and its static variables */
    public function listBound(Lambda $closure): array
    {
        return [...array_map(strval(...), array_keys($this->getUsed($closure))), ...array_keys(Program::listStatics($closure->function))];
    }

    /**
     * @param list<mixed> $target
     * @return array<string, mixed>
     */
    private function getStatics(array $target): array
    {
        $function = $this->findFunction($target);
        $lambda = $target[0] === 'closure' ? $target[1] : null;
        $class = $lambda === null ? ($target[0] === 'method' ? $function?->class : null) : $lambda->scope;
        return $function === null ? [] : ($lambda === null ? [] : $this->getUsed($lambda)) + $this->interpreter->readStatics($function, $class, $lambda);
    }

    /** @return array<string, mixed>|null */
    private function describeGlobal(string $name): ?array
    {
        $name = ltrim($name, '\\');
        $isOwn = array_key_exists($name, $this->interpreter->defined);
        if (!$isOwn && ((!HostNames::hasConstant($name) && !in_array($name, ['STDIN', 'STDOUT', 'STDERR'], true)) || str_contains($name, '::'))) {
            return null;
        }
        $host = $isOwn || PHP_VERSION_ID < 80400 ? null : new \ReflectionConstant($name);
        return ['name' => $host?->getName() ?? $name, 'file' => $isOwn ? $this->interpreter->declared[$name][1] ?? $this->interpreter->definedIn[$name] ?? false : false, 'extension' => $isOwn || PHP_VERSION_ID < 80500 ? null : $host?->getExtensionName(), 'isPersistent' => !$isOwn, 'isDeprecated' => $isOwn ? $this->isDeprecated(['global', $name]) : $host?->isDeprecated() === true];
    }

    private function writeGlobal(string $name): string
    {
        $isOwn = array_key_exists($name, $this->interpreter->defined);
        $value = $isOwn ? $this->interpreter->defined[$name] : @constant($name);
        if ($value instanceof Obj || $value instanceof Lambda) {
            $value = $this->interpreter->toString($value);
        }
        return $this->text->writeConstant($name, $value, !$isOwn, $this->describeGlobal($name)['isDeprecated'] ?? false);
    }

    /** @param list<mixed> $target */
    private function write(array $target, ?Obj $object): string
    {
        $class = in_array($target[0], ['class', 'method', 'property', 'constant'], true) ? $this->interpreter->need($target[1]) : null;
        return match ($target[0]) {
            'class' => $this->text->writeClass($class ?? throw new \LogicException('No class'), $object),
            'method' => $this->text->writeMethod($class ?? throw new \LogicException('No class'), $target[2]),
            'invoke' => $this->text->writeInvoke($target[1]),
            'function', 'closure', 'hook' => $this->text->writeFunction($this->findFunction($target), $target, null),
            'param' => $this->text->writeParameter($target[1], $target[2]),
            'property' => $this->text->writeProperty($target[1], $target[2]),
            'constant' => $this->text->writeClassConstant($class ?? throw new \LogicException('No class'), $target[2]),
            'global' => $this->writeGlobal($target[1]),
            default => throw new \LogicException($target[0]),
        };
    }

    /** @param list<mixed> $target */
    private function makeAttribute(array $target, int $index): Obj
    {
        $all = $this->listAttributes($target);
        $kinds = ['class' => 1, 'function' => 2, 'closure' => 2, 'method' => 4, 'hook' => 4, 'property' => 8, 'constant' => 16, 'param' => 32, 'global' => 64];
        [$class, $file, $isStrict] = $this->findPlace($target);
        return (new Attributes($this->interpreter))->create($all[$index], $this->isMethod($target) ? $kinds['method'] : $kinds[$target[0]], $all, $class, $file, $isStrict, $target[0] === 'hook');
    }

    /**
     * Whether it is the closure of a method, which PHP takes for that method.
     *
     * @param list<mixed> $target
     */
    private function isMethod(array $target): bool
    {
        return $target[0] === 'closure' && $target[1]->isMade() && ($target[1]->magic !== null || $target[1]->function->class !== null);
    }

    /** @param list<mixed> $target */
    private function writeAttribute(array $target, int $index): string
    {
        $attribute = $this->listAttributes($target)[$index];
        [$class, $file, $isStrict] = $this->findPlace($target);
        return $this->text->writeAttribute($attribute->name->toString(), array_values($attribute->args), $class, new FunctionDef('', $attribute, [], null, [], $file, $isStrict, false, false, $class));
    }

    /**
     * @param list<mixed> $target
     * @return array{?ClassDef, string, bool} the class whose code it is, its file, and whether that has strict types
     */
    private function findPlace(array $target): array
    {
        $class = $this->classOf($target);
        if ($target[0] === 'global') {
            return [null, $this->interpreter->declared[$target[1]][1] ?? '', $this->interpreter->declared[$target[1]][2] ?? false];
        }
        $of = $target[0] === 'param' ? $target[1] : $target;
        $function = in_array($of[0], ['class', 'property', 'constant'], true) ? null : $this->findFunction($of);
        return [$class, $function->file ?? $class->file ?? '', $function->isStrict ?? $class->isStrict ?? false];
    }

    /** @param list<mixed> $target */
    public function findFunction(array $target): ?FunctionDef
    {
        return match ($target[0]) {
            'method' => $this->interpreter->need($target[1])->getMethod($target[2]),
            'function' => $this->interpreter->program->findFunction(ltrim($target[1], '\\')),
            'closure', 'invoke' => $target[1] === null || $target[1]->native !== null ? null : ($target[1]->magic === null ? $target[1]->function : $target[1]->magic->getMethod($target[1]->object === null ? '__callStatic' : '__call')),
            'hook' => $this->interpreter->need($target[1])->properties[$target[2]]->hooks[$target[3]] ?? null,
            default => throw new \LogicException("{$target[0]} is no function"),
        };
    }

    /**
     * The function of PHP that this is, if PHP itself has it: it knows best how it is declared.
     *
     * @param list<mixed> $target
     */
    public function findHostFunction(array $target): ?\ReflectionFunctionAbstract
    {
        $function = $this->findFunction($target);
        if ($target[0] === 'closure' || $target[0] === 'function') {
            $name = $target[0] === 'closure' ? $target[1]->native : ltrim($target[1], '\\');
            if ($function === null) {
                return $name !== null && HostNames::hasFunction($name) ? new \ReflectionFunction($name) : null;
            }
            if ($this->interpreter->isCommandLine && $function->class === null && str_starts_with($function->file, Program::getStubDirectory()) && function_exists($function->name)) {
                return new \ReflectionFunction($function->name);
            }
        }
        if (!$this->interpreter->isCommandLine || $target[0] === 'hook' || $target[0] === 'invoke' || $target[0] === 'function') {
            return null;
        }
        $class = $function === null ? ($target[0] === 'method' ? $this->interpreter->need($target[1]) : null) : $function->class;
        $name = $function->name ?? $target[2] ?? '';
        return $class !== null && self::isInternal($class) && (class_exists($class->name, false) || interface_exists($class->name, false)) && method_exists($class->name, $name) && ($class->name !== 'Closure' || strtolower($name) !== '__invoke') ? new \ReflectionMethod($class->name, $name) : null;
    }

    /**
     * @param list<mixed> $target
     * @return array<string, mixed>|null null when there is none
     */
    public function describeFunction(array $target): ?array
    {
        if ($target[0] === 'invoke') {
            return $this->describeInvoke($target[1]);
        }
        if ($target[0] === 'closure' && $target[1]->magic !== null && $this->interpreter->isCommandLine) {
            return [
                'file' => false, 'line' => false, 'end' => false, 'doc' => false, 'name' => $target[1]->function->name, 'class' => $target[1]->magic->name, 'visibility' => 'public', 'isStatic' => $target[1]->object === null, 'isAbstract' => false, 'isFinal' => false,
                'isGenerator' => false, 'isInternal' => true, 'extension' => false, 'byRef' => false, 'returns' => null, 'required' => 0,
                'params' => [['name' => 'arguments', 'type' => $this->describeType(new Node\Identifier('mixed')), 'isOptional' => true, 'hasDefault' => false, 'isVariadic' => true, 'byRef' => false, 'isPromoted' => false]],
            ];
        }
        $function = $this->findFunction($target);
        $host = $this->interpreter->isCommandLine ? $this->findHostFunction($target) : null;
        if ($host instanceof \ReflectionFunction && $function !== null) {
            return $this->describeNative($host);
        }
        if ($host instanceof \ReflectionMethod) {
            return [
                'class' => $host->getDeclaringClass()->getName(), 'visibility' => $host->isPrivate() ? 'private' : ($host->isProtected() ? 'protected' : 'public'), 'isStatic' => $host->isStatic(),
                'isAbstract' => $host->isAbstract(), 'isFinal' => $host->isFinal(),
            ] + $this->describeNative($host);
        }
        if ($function === null && $target[0] === 'method' && $this->interpreter->need($target[1])->hasEnumMethod($target[2])) {
            $enum = $this->interpreter->need($target[1]);
            $host = $enum->node instanceof Stmt\Enum_ && $enum->node->scalarType === null && strtolower($target[2]) !== 'cases' ? null : $this->findEnumMethod($target[2]);
            return $host === null ? null : ['class' => $enum->name, 'isStatic' => true] + $this->describeNative($host);
        }
        if ($function === null) {
            $native = $target[0] === 'closure' ? $target[1]->native : ($target[0] === 'function' ? ltrim($target[1], '\\') : null);
            if ($native !== null && $this->interpreter->isCommandLine && $target[0] === 'function') {
                if ($this->interpreter->natives->call('function_exists', [$native], false) !== true) {
                    return null;
                }
                if (!function_exists($native)) {
                    throw $this->interpreter->unsupported("Reflection of {$native}() is not modelled");
                }
            }
            return $native !== null && HostNames::hasFunction($native) ? $this->describeNative(new \ReflectionFunction($native)) : null;
        }
        $class = $target[0] === 'closure' ? $target[1]->scope ?? $function->class : $function->class;
        $params = [];
        $required = 0;
        foreach ($function->params as $index => $param) {
            $isOptional = true;
            foreach (array_slice($function->params, $index) as $later) {
                $isOptional = $isOptional && ($later->default !== null || $later->variadic);
            }
            $required += $isOptional ? 0 : 1;
            $type = $param->type === null ? null : $this->describeType($param->type, $class);
            if ($type !== null && $param->default instanceof Expr\ConstFetch && $param->default->name->toLowerString() === 'null') {
                $type = $type['isNullable'] || $type['kind'] === 'named' ? ['isNullable' => true] + $type : ['kind' => 'union', 'isNullable' => true, 'types' => [...($type['kind'] === 'union' ? $type['types'] : [$type]), $this->describeType(new Node\Identifier('null'))]];
            }
            $params[] = [
                'name' => $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '',
                'type' => $type,
                'isOptional' => $isOptional,
                'hasDefault' => $param->default !== null && $isOptional,
                'isVariadic' => $param->variadic,
                'byRef' => $param->byRef,
                'isPromoted' => $param->flags !== 0 || $param->hooks !== [],
            ];
        }
        $node = $function->node;
        $isStub = $class !== null ? self::isInternal($class) : str_starts_with($function->file, Program::getStubDirectory());
        return $this->place($function->file, $node, $isStub) + [
            'name' => $function->name,
            'class' => $class?->name,
            'visibility' => $function->visibility,
            'isStatic' => $function->isStatic || ($node instanceof Expr\Closure && $node->static) || ($node instanceof Expr\ArrowFunction && $node->static),
            'isAbstract' => $function->body === null && $class !== null,
            'isFinal' => $function->isFinal || (($node instanceof Stmt\ClassMethod || $node instanceof Node\PropertyHook) && $node->isFinal()),
            'isGenerator' => $function->isGenerator,
            'isInternal' => $isStub,
            'byRef' => $function->byRef,
            'returns' => $function->returnType === null ? ($node instanceof Node\PropertyHook && $node->name->toLowerString() === 'set' ? $this->describeType(new Node\Identifier('void')) : null) : $this->describeType($function->returnType, $class),
            'params' => $params,
            'required' => $required,
        ];
    }

    /** @return array<string, mixed> */
    private function describeNative(\ReflectionFunctionAbstract $function): array
    {
        $show = static function (?\ReflectionType $type) use (&$show): ?array {
            return match (true) {
                $type === null => null,
                $type instanceof \ReflectionNamedType => ['kind' => 'named', 'name' => $type->getName(), 'isNullable' => $type->allowsNull(), 'isBuiltin' => $type->isBuiltin()],
                default => ['kind' => $type instanceof \ReflectionUnionType ? 'union' : 'intersection', 'types' => array_map($show, $type->getTypes()), 'isNullable' => $type->allowsNull()],
            };
        };
        $params = [];
        foreach ($function->getParameters() as $param) {
            $params[] = ['name' => $param->getName(), 'type' => $show($param->getType()), 'isOptional' => $param->isOptional(), 'hasDefault' => $param->isDefaultValueAvailable(), 'isVariadic' => $param->isVariadic(), 'byRef' => $param->isPassedByReference(), 'byValue' => $param->canBePassedByValue(), 'isPromoted' => false];
        }
        return [
            'file' => false, 'line' => false, 'end' => false, 'doc' => false, 'name' => $function->getName(), 'class' => null, 'visibility' => 'public', 'isStatic' => false, 'isAbstract' => false, 'isFinal' => false,
            'isGenerator' => false, 'isInternal' => true, 'byRef' => $function->returnsReference(), 'returns' => $show($function->getReturnType()), 'params' => $params, 'required' => $function->getNumberOfRequiredParameters(),
            'tentative' => $show($function->getTentativeReturnType()),
            'extension' => $function->getExtensionName(),
        ];
    }

    /**
     * The method __invoke() that PHP makes for a closure.
     *
     * @return array<string, mixed>
     */
    private function describeInvoke(?Lambda $closure): array
    {
        $about = $closure === null ? ['isGenerator' => false, 'byRef' => false, 'returns' => null, 'params' => [], 'required' => 0] : $this->describeFunction(['closure', $closure]) ?? throw new \LogicException('It has no function');
        $function = $closure === null ? null : $this->findFunction(['closure', $closure]);
        foreach ($about['params'] as $index => $param) {
            $about['params'][$index]['hasDefault'] = false;
            $type = $function?->params[$index]->type;
            $about['params'][$index]['type'] = $type === null ? $param['type'] : ['isNullable' => $param['type']['isNullable']] + $this->describeType($type);
        }
        return ['name' => '__invoke', 'class' => 'Closure', 'visibility' => 'public', 'isStatic' => false, 'isAbstract' => false, 'isFinal' => false, 'file' => false, 'line' => false, 'end' => false, 'doc' => false, 'isInternal' => true, 'extension' => false] + $about;
    }

    /** @return array{kind: string, isNullable: bool, name?: string, isBuiltin?: bool, types?: list<array<string, mixed>>} */
    public function describeType(Node $type, ?ClassDef $class = null): array
    {
        $describe = fn (Node $part) => $this->describeType($part, $class);
        if ($type instanceof Node\NullableType) {
            return ['isNullable' => true] + $describe($type->type);
        }
        if ($type instanceof Node\IntersectionType) {
            return ['kind' => 'intersection', 'isNullable' => false, 'types' => array_map($describe, array_values($type->types))];
        }
        if ($type instanceof Node\UnionType) {
            $types = array_map($describe, array_values($type->types));
            $isNull = static fn (array $one) => ($one['name'] ?? null) === 'null';
            $others = array_values(array_filter($types, static fn (array $one) => !$isNull($one)));
            $isNullable = count($others) < count($types);
            if (count($others) === 1 && count($types) === 2 && $others[0]['kind'] === 'named') {
                return ['isNullable' => true] + $others[0];
            }
            if ($this->interpreter->isCommandLine && in_array('iterable', array_column($types, 'name'), true)) {
                $names = array_column($types, 'name');
                array_splice($types, (int) array_search('iterable', $names, true), 1, [['kind' => 'named', 'name' => 'Traversable', 'isNullable' => false, 'isBuiltin' => false], ...(in_array('array', $names, true) ? [] : [$describe(new Node\Identifier('array'))])]);
            }
            $rank = static fn (array $one) => ($one['isBuiltin'] ?? false) || ($one['name'] ?? null) === 'static' ? (int) array_search($one['name'], self::ORDER, true) : -1;
            usort($types, static fn (array $a, array $b) => $rank($a) <=> $rank($b));
            return ['kind' => 'union', 'isNullable' => $isNullable, 'types' => $types];
        }
        $name = $type instanceof Node\Identifier || $type instanceof Node\Name ? $type->toString() : throw new \LogicException($type->getType());
        if (PHP_VERSION_ID >= 80500 && $class !== null && !$class->node instanceof Stmt\Trait_ && $class->node->name !== null) {
            $name = match (strtolower($name)) {
                'self' => $class->name,
                'parent' => $class->parent->name ?? $name,
                default => $name,
            };
        }
        $isBuiltin = str_contains(self::BUILT_IN, ' ' . strtolower($name) . ' ');
        return ['kind' => 'named', 'name' => $isBuiltin ? strtolower($name) : $name, 'isNullable' => in_array(strtolower($name), ['null', 'mixed'], true), 'isBuiltin' => $isBuiltin && strtolower($name) !== 'static'];
    }

    /** @return array<string, mixed>|null */
    private function describeSettable(PropertyDef $property): ?array
    {
        $param = isset($property->hooks['set']) ? $property->hooks['set']->params[0] ?? null : null;
        return match (true) {
            $param !== null => $param->type === null ? null : $this->describeType($param->type, $property->class),
            $property->hooks !== [] && !$property->isBacked => $this->describeType(new Node\Identifier('never')),
            default => $property->type === null ? null : $this->describeType($property->type, $property->class),
        };
    }

    /** @return array<string, mixed>|null */
    public function describeProperty(string $class, string $name): ?array
    {
        $of = $this->interpreter->need($class);
        $property = $of->properties[$name] ?? null;
        if ($property === null && $of->node instanceof Stmt\Enum_ && ($name === 'name' || ($name === 'value' && $of->node->scalarType !== null))) {
            $type = $name === 'name' || $of->node->scalarType === null ? new Node\Identifier('string') : $of->node->scalarType;
            return ['class' => $of->name, 'type' => $this->describeType($type), 'settable' => $this->describeType($type), 'visibility' => 'public', 'writeVisibility' => 'protected', 'isReadonly' => true, 'isStatic' => false, 'isPromoted' => false, 'hasDefault' => false, 'doc' => false, 'hooks' => [], 'isVirtual' => false, 'isAbstract' => false, 'isFinal' => false];
        }
        if ($property === null || ($property->visibility === 'private' && $property->class !== $of)) {
            return null;
        }
        $isPromoted = false;
        foreach ($property->class->getMethod('__construct')->params ?? [] as $param) {
            $isPromoted = $isPromoted || (($param->flags !== 0 || $param->hooks !== []) && $param->var instanceof Expr\Variable && $param->var->name === $name && $property->default === null);
        }
        return [
            'class' => $property->class->name,
            'type' => $property->type === null ? null : $this->describeType($property->type, $property->class),
            'settable' => $this->describeSettable($property),
            'visibility' => $property->visibility,
            'writeVisibility' => $property->isReadonly && $property->writeVisibility === 'public' && ($property->flags & Modifiers::PUBLIC_SET) === 0 && PHP_VERSION_ID >= 80400 ? 'protected' : $property->writeVisibility,
            'isReadonly' => $property->isReadonly,
            'isStatic' => $property->isStatic,
            'isPromoted' => $isPromoted,
            'hasDefault' => $property->default !== null || ($property->type === null && !$isPromoted && ($property->hooks === [] || $property->isBacked)),
            'doc' => ($this->interpreter->isCommandLine && !self::isInternal($property->class) ? $this->findPropertyDoc($property->class, $name) : $property->doc) ?? false,
            'hooks' => array_keys($property->hooks),
            'isVirtual' => $property->hooks !== [] && !$property->isBacked,
            'isAbstract' => ($property->flags & Modifiers::ABSTRACT) !== 0 || $property->class->node instanceof Stmt\Interface_,
            'isFinal' => ($property->flags & Modifiers::FINAL) !== 0 || ($property->writeVisibility === 'private' && $property->visibility !== 'private'),
        ];
    }

    /** @return array<string, mixed>|null */
    public function describeConstant(string $class, string $name): ?array
    {
        $found = $this->interpreter->need($class);
        if (array_key_exists($name, $found->cases)) {
            foreach ($found->node->stmts as $statement) {
                if ($statement instanceof Stmt\EnumCase && $statement->name->toString() === $name) {
                    $doc = $this->findDoc($found->file, $statement);
                }
            }
            return ['class' => $found->name, 'visibility' => 'public', 'isFinal' => false, 'isCase' => true, 'type' => null, 'doc' => $doc ?? false];
        }
        if (!isset($found->constants[$name])) {
            return null;
        }
        [, $owner, $node] = $found->constants[$name];
        return [
            'class' => $owner->name,
            'visibility' => $node->isPrivate() ? 'private' : ($node->isProtected() ? 'protected' : 'public'),
            'isFinal' => $node->isFinal(),
            'isCase' => false,
            'type' => $node->type === null ? null : $this->describeType($node->type, $owner),
            'doc' => self::isInternal($owner) ? false : $this->findDoc($owner->file, array_values(array_filter($node->consts, static fn (Node\Const_ $one) => $one->name->toString() === $name))[0] ?? $node, $node),
        ];
    }

    /** @param list<mixed> $target */
    private function getDefault(array $target, int $index): mixed
    {
        $function = $this->findFunction($target);
        $host = $this->findHostFunction($target);
        if ($host !== null) {
            return $host->getParameters()[$index]->getDefaultValue();
        }
        if ($function === null) {
            throw new \LogicException('It has no function');
        }
        return $this->interpreter->evaluateIn($function->params[$index]->default ?? throw new \LogicException('It has no default'), $function);
    }

    /** @param list<mixed> $target */
    private function nameConstant(array $target, int $index): ?string
    {
        $host = $this->findHostFunction($target);
        if ($host !== null) {
            return $host->getParameters()[$index]->getDefaultValueConstantName();
        }
        $default = $this->findFunction($target)->params[$index]->default ?? null;
        return match (true) {
            $default instanceof Expr\ConstFetch && !in_array($default->name->toLowerString(), ['null', 'true', 'false'], true) => $this->interpreter->isCommandLine ? ($default->name->getAttribute('namespacedName') ?? $default->name)->toString() : $default->name->toString(),
            $default instanceof Expr\ClassConstFetch && $default->name instanceof Node\Identifier && $default->name->toLowerString() === 'class' && $this->interpreter->isCommandLine => null,
            $default instanceof Expr\ClassConstFetch && $default->class instanceof Node\Name && $default->name instanceof Node\Identifier => "{$default->class->toString()}::{$default->name->toString()}",
            default => null,
        };
    }

    /**
     * @param list<mixed> $target
     * @return list<Node\Attribute>
     */
    private function listAttributes(array $target): array
    {
        $given = $this->interpreter->isCommandLine ? $this->findHostAttributes($target) : null;
        if ($given !== null) {
            return array_map(static fn (\ReflectionAttribute $one) => new Node\Attribute(new Node\Name\FullyQualified($one->getName()), array_map(
                static fn (int|string $name, mixed $value) => new Node\Arg(BuilderHelpers::normalizeValue($value), name: is_string($name) ? new Node\Identifier($name) : null),
                array_keys($one->getArguments()),
                $one->getArguments(),
            )), $given);
        }
        if ($target[0] === 'param') {
            $groups = $this->findFunction($target[1])->params[$target[2]]->attrGroups ?? [];
        } elseif ($target[0] === 'class') {
            $groups = $this->interpreter->need($target[1])->node->attrGroups;
        } elseif ($target[0] === 'property') {
            $groups = $this->interpreter->need($target[1])->properties[$target[2]]->attributes ?? [];
        } elseif ($target[0] === 'global') {
            $groups = $this->interpreter->declared[$target[1]][0]->attrGroups ?? [];
        } elseif ($target[0] === 'constant') {
            $class = $this->interpreter->need($target[1]);
            $groups = isset($class->constants[$target[2]]) ? $class->constants[$target[2]][2]->attrGroups : [];
            foreach ($class->node->stmts as $statement) {
                if ($statement instanceof Stmt\EnumCase && $statement->name->toString() === $target[2]) {
                    $groups = $statement->attrGroups;
                }
            }
        } else {
            $node = $this->findFunction($target)?->node;
            $groups = $node instanceof Node\PropertyHook || $node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_ || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction ? $node->attrGroups : [];
        }
        return array_merge([], ...array_map(static fn (Node\AttributeGroup $group) => array_values($group->attrs), array_values($groups)));
    }

    /**
     * The attributes of something that PHP itself has.
     *
     * @param list<mixed> $target
     * @return list<\ReflectionAttribute<object>>|null
     */
    private function findHostAttributes(array $target): ?array
    {
        if ($target[0] === 'global') {
            return array_key_exists($target[1], $this->interpreter->defined) || PHP_VERSION_ID < 80500 || !HostNames::hasConstant($target[1]) ? null : (new \ReflectionConstant($target[1]))->getAttributes();
        }
        if ($target[0] === 'class') {
            return self::isInternal($this->interpreter->need($target[1])) && (class_exists($target[1], false) || interface_exists($target[1], false)) ? (new \ReflectionClass($target[1]))->getAttributes() : null;
        }
        if ($target[0] === 'param') {
            return $this->findHostFunction($target[1])?->getParameters()[$target[2]]->getAttributes();
        }
        return in_array($target[0], ['function', 'closure', 'method'], true) ? $this->findHostFunction($target)?->getAttributes() : null;
    }

    /** @param list<mixed> $target */
    private function classOf(array $target): ?ClassDef
    {
        return match ($target[0]) {
            'class' => $this->interpreter->need($target[1]),
            'property' => $this->interpreter->need($target[1])->properties[$target[2]]->class,
            'constant' => $this->interpreter->need($target[1]),
            'global' => null,
            'param' => $this->classOf($target[1]),
            'closure' => $target[1]->scope,
            default => $this->findFunction($target)?->class,
        };
    }

    /**
     * @param list<mixed> $target
     * @return array<int|string, mixed>
     */
    private function readArguments(array $target, int $index): array
    {
        $values = [];
        $attribute = $this->listAttributes($target)[$index];
        [$class, $file, $isStrict] = $this->findPlace($target);
        foreach ($attribute->args as $position => $arg) {
            $values[$arg->name?->toString() ?? $position] = $this->interpreter->evaluateIn($arg->value, new FunctionDef('', $attribute, [], null, [], $file, $isStrict, false, false, $class));
        }
        return $values;
    }

    private function isInitialized(Obj $object, string $name, string $class): bool
    {
        if ($object->lazy !== null) {
            $this->interpreter->wake($object, $name);
        }
        $object = $object->instance ?? $object;
        $own = $this->interpreter->classOf($object);
        $key = isset($own->shadowed["\0{$class}\0{$name}"]) ? "\0{$class}\0{$name}" : $name;
        return array_key_exists($key, $object->props);
    }

    /** @param array<int|string, mixed> $args */
    private function call(string $class, string $name, ?Obj $object, array $args): mixed
    {
        $method = $this->interpreter->need($class)->getMethod($name) ?? throw new \LogicException($name);
        // PHP calls this very method, even if the class of the object has another one.
        if ($object !== null && !$method->isStatic && $method->visibility !== 'private' && !$this->interpreter->isCommandLine) {
            $method = $this->interpreter->classOf($object)->getMethod($name) ?? $method;
        }
        return $this->interpreter->callWeakly(fn () => $this->interpreter->call($method, $args, $method->isStatic ? null : $object, $object === null ? $this->interpreter->need($class) : $this->interpreter->classOf($object)));
    }

    /** @param list<mixed> $target */
    private function close(array $target, ?Obj $object): Lambda
    {
        $function = $this->findFunction($target);
        return $function === null
            ? ($target[0] === 'function' ? $this->interpreter->toLambda($target[1]) : null) ?? throw $this->interpreter->unsupported('A closure of this method of PHP is not modelled')
            : new Lambda($function, [], $function->isStatic ? null : $object, $function->class, $object->class ?? $function->class?->name);
    }
}
