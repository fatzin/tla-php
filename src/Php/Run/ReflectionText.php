<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\BuilderHelpers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;

/** Writes classes, functions and what is in them as __toString() of the Reflection classes does. PHP itself writes its own. */
final class ReflectionText
{
    public function __construct(private readonly Interpreter $interpreter, private readonly Reflector $reflector)
    {
    }

    /** The class of PHP that a stand-in stands for, or null for a class of the program. */
    private function findHost(?ClassDef $class): ?\ReflectionClass
    {
        if ($class === null || !Reflector::isInternal($class)) {
            return null;
        }
        $name = $class->name;
        return class_exists($name, false) || interface_exists($name, false) ? new \ReflectionClass($name) : throw $this->interpreter->unsupported("Writing {$name} as text is not modelled");
    }

    public function writeClass(ClassDef $class, ?Obj $object): string
    {
        $host = $this->findHost($class);
        $text = $host === null ? $this->writeOwnClass($class) : (string) $host;
        if ($object === null) {
            return $text;
        }
        $dynamic = [];
        foreach ($object instanceof Lambda ? [] : $this->interpreter->listSlots($object) as $key => $def) {
            if ($def === null && !$this->hasProperty($this->interpreter->classOf($object), Interpreter::plainKey($key))) {
                $dynamic[] = '    Property [ <dynamic> public $' . Interpreter::plainKey($key) . " ]\n";
            }
        }
        $text = preg_replace('/^(Class|Enum|Interface|Trait) \[/m', 'Object of class [', $text, 1);
        $at = strrpos($text, "\n  - Methods [");
        return substr($text, 0, $at) . "\n  - Dynamic properties [" . count($dynamic) . "] {\n" . implode('', $dynamic) . "  }\n" . substr($text, $at);
    }

    private function writeOwnClass(ClassDef $class): string
    {
        $about = $this->reflector->describeClass($class);
        $node = $class->node;
        $head = match ($about['kind']) {
            'interface' => 'Interface [ ', 'trait' => 'Trait [ ', 'enum' => 'Enum [ ', default => 'Class [ ',
        } . '<user> ';
        $hasHooks = array_filter($class->properties, static fn (PropertyDef $property) => $property->hooks !== []) !== [];
        if ($hasHooks || ($about['kind'] === 'class' && $class->isA('Traversable'))) {
            $head .= '<iterateable> ';
        }
        $isAbstract = $about['kind'] === 'class' && ($about['isAbstract'] || array_filter($class->methods, static fn (FunctionDef $method) => $method->body === null) !== []);
        $head .= match ($about['kind']) {
            'class' => ($isAbstract ? 'abstract ' : '') . ($about['isFinal'] ? 'final ' : '') . ($about['isReadonly'] ? 'readonly ' : '') . 'class ',
            default => "{$about['kind']} ",
        } . $this->interpreter->showClass($class->name);
        if ($node instanceof Stmt\Enum_ && $node->scalarType !== null) {
            $head .= ': ' . $node->scalarType->toString();
        }
        $head .= $class->parent === null ? '' : ' extends ' . $this->interpreter->showClass($class->parent->name);
        $head .= $about['interfaces'] === [] ? '' : ($about['kind'] === 'interface' ? ' extends ' : ' implements ') . implode(', ', $about['interfaces']);
        $text = ($about['doc'] === false ? '' : "{$about['doc']}\n") . "{$head} ] {\n  @@ {$about['file']} {$about['line']}-{$about['end']}\n";

        if ($about['cases'] !== []) {
            $cases = [];
            foreach ($about['cases'] as $name) {
                $case = $this->interpreter->case($class, $name);
                $doc = $this->reflector->describeConstant($class->name, $name)['doc'] ?? false;
                $cases[] = ($doc === false ? '' : "    {$doc}\n") . "    Case {$name}" . (array_key_exists('value', $case->props) ? " = {$case->props['value']}" : '') . "\n";
            }
            $text .= $this->writeList('Enum cases', $cases);
        }
        $constants = [];
        foreach ($about['constants'] as [, $name]) {
            if (!array_key_exists($name, $class->cases)) {
                $constants[] = '    ' . $this->writeClassConstant($class, $name, '    ');
            }
        }
        $properties = $methods = [[], []];
        foreach ($this->listProperties($class, $about) as [$isStatic, $written]) {
            $properties[$isStatic][] = $written;
        }
        foreach ($this->listMethods($class, $about) as [$isStatic, $written]) {
            $methods[$isStatic][] = $written;
        }
        return $text . $this->writeList('Constants', $constants) . $this->writeList('Static properties', $properties[1]) . $this->writeList('Static methods', $methods[1], "\n")
            . $this->writeList('Properties', $properties[0]) . $this->writeList('Methods', $methods[0], "\n") . "}\n";
    }

    /** @param list<string> $items */
    private function writeList(string $title, array $items, string $between = ''): string
    {
        return "\n  - {$title} [" . count($items) . "] {\n" . implode($between, $items) . "  }\n";
    }

    /**
     * @param array<string, mixed> $about
     * @return list<array{int, string}> whether each is static, and how it is written
     */
    private function listProperties(ClassDef $class, array $about): array
    {
        $found = [];
        $isListed = [];
        foreach ($about['properties'] as [$owner, $name]) {
            $of = $this->interpreter->need($owner);
            if (Reflector::isInternal($of)) {
                continue;
            }
            $isListed[$name] = true;
            $found[] = [(int) ($this->reflector->describeProperty($class->name, $name)['isStatic'] ?? false), $this->writeProperty($class->name, $name, '    ')];
        }
        foreach ($this->findHost($this->findInternalParent($class))?->getProperties() ?? [] as $property) {
            if (!$property->isPrivate() && !isset($isListed[$property->getName()])) {
                $found[] = [(int) $property->isStatic(), "    {$property}"];
            }
        }
        return $found;
    }

    /**
     * @param array<string, mixed> $about
     * @return list<array{int, string}>
     */
    private function listMethods(ClassDef $class, array $about): array
    {
        $found = [];
        $isListed = [];
        foreach ($about['methods'] as [$owner, $name]) {
            $method = $class->getMethod($name);
            if ($method !== null && ($method->class === $class || !Reflector::isInternal($this->interpreter->need($owner))) && ($method->visibility !== 'private' || $method->class === $class)) {
                $isListed[strtolower($name)] = true;
                $found[] = [(int) $method->isStatic, $this->writeMethod($class, $name, '    ')];
            } elseif ($method === null) {
                $found[] = [1, $this->writeMethod($class, $name, '    ')];
            }
        }
        $hosts = [$this->findHost($this->findInternalParent($class))];
        foreach ($about['interfaces'] as $interface) {
            $hosts[] = $this->findHost($this->interpreter->need($interface));
        }
        foreach (array_filter($hosts) as $host) {
            foreach ($host->getMethods() as $method) {
                $key = strtolower($method->getName());
                if (!$method->isPrivate() && !isset($isListed[$key]) && !$class->isEnum()) {
                    $isListed[$key] = true;
                    $found[] = [(int) $method->isStatic(), $this->indent($this->writeHostMethod($method, $class), '    ')];
                }
            }
        }
        return $found;
    }

    private function findInternalParent(ClassDef $class): ?ClassDef
    {
        for ($at = $class->parent; $at !== null && !Reflector::isInternal($at); $at = $at->parent) {
        }
        return $at;
    }

    private function writeHostMethod(\ReflectionMethod $method, ClassDef $class): string
    {
        $text = (string) $method;
        $owner = $method->getDeclaringClass()->getName();
        return $owner === $class->name || str_contains(strtok($text, '>'), ', inherits ') ? $text : (string) preg_replace('/<internal:\w+(, deprecated)?/', "$0, inherits {$owner}", $text, 1);
    }

    private function indent(string $text, string $indent): string
    {
        return (string) preg_replace('/^(?=.)/m', $indent, $text);
    }

    public function writeMethod(ClassDef $class, string $name, string $indent = ''): string
    {
        $function = $class->getMethod($name);
        if ($function === null && $class->node instanceof Stmt\Interface_) {
            return $this->indent((string) $this->reflector->findEnumMethod($name), $indent);
        }
        if ($function === null) {
            $about = $this->reflector->describeFunction(['method', $class->name, $name]) ?? throw new \LogicException($name);
            $text = (string) $this->reflector->findEnumMethod($name);
            $text = (string) preg_replace('/<internal:\w+(, prototype \w+)?> abstract /', '<internal, prototype ' . ($about['name'] === 'cases' ? 'UnitEnum' : 'BackedEnum') . '> ', $text);
            return $this->indent($text, $indent);
        }
        if ($function->class !== null && Reflector::isInternal($function->class)) {
            $host = $this->findHost($function->class);
            if ($host?->hasMethod($name) !== true) {
                throw $this->interpreter->unsupported("Writing {$class->name}::{$name}() as text is not modelled");
            }
            return $this->indent($this->writeHostMethod($host->getMethod($name), $class), $indent);
        }
        return $this->writeFunction($function, ['method', $class->name, $name], $class, $indent);
    }

    /** @param list<mixed> $target as Reflector has it */
    public function writeFunction(?FunctionDef $function, array $target, ?ClassDef $class, string $indent = ''): string
    {
        $isClosure = $target[0] === 'closure';
        if ($function === null) {
            $text = (string) new \ReflectionFunction($isClosure ? $target[1]->native : ltrim($target[1], '\\'));
            return $isClosure ? 'Closure' . substr($text, strlen('Function')) : $text;
        }
        $about = $this->reflector->describeFunction($target) ?? throw new \LogicException('It has no function');
        if ($isClosure && $target[1]->magic !== null) {
            return 'Closure [ <internal' . ($this->reflector->isDeprecated($target) ? ', deprecated' : '') . '> ' . ($about['isStatic'] ? 'static ' : '') . "public method {$about['name']} ] {\n\n  - Parameters [1] {\n    {$this->writeInvoked($about['params'][0], 0)}\n  }\n}\n";
        }
        $owner = $isClosure ? ($function->class ?? $target[1]->scope) : $function->class;
        $traits = '<user';
        if ($this->reflector->isDeprecated($target)) {
            $traits .= ', deprecated';
        }
        if (!$isClosure && $class !== null && $owner !== null) {
            if ($owner !== $class) {
                $traits .= ', inherits ' . $this->interpreter->showClass($owner->name);
            } elseif (($other = $owner->parent?->getMethod($function->name)) !== null && $other->visibility !== 'private') {
                $traits .= ', overwrites ' . $this->interpreter->showClass($other->class->name ?? '');
            }
            $prototype = $this->reflector->findPrototype($owner, $function->name);
            if ($prototype !== null) {
                $traits .= ", prototype {$prototype->name}";
            }
        }
        if (!$isClosure && $owner !== null && strtolower($function->name) === '__construct') {
            $traits .= ', ctor';
        }
        $words = ($about['isAbstract'] ? 'abstract ' : '') . ($about['isFinal'] ? 'final ' : '') . ($about['isStatic'] ? 'static ' : '');
        $words .= $owner === null ? 'function ' : "{$about['visibility']} method ";
        $kind = $isClosure ? 'Closure' : ($owner === null ? 'Function' : 'Method');
        $text = ($about['doc'] === false ? '' : "{$indent}{$about['doc']}\n") . "{$indent}{$kind} [ {$traits}> {$words}" . ($function->byRef ? '&' : '') . "{$about['name']} ] {\n{$indent}  @@ {$about['file']} {$about['line']} - {$about['end']}\n";
        if ($isClosure) {
            $names = $this->reflector->listBound($target[1]);
            if ($names !== []) {
                $text .= "\n{$indent}  - Bound Variables [" . count($names) . "] {\n";
                foreach ($names as $index => $name) {
                    $text .= "{$indent}      Variable #{$index} [ \${$name} ]\n";
                }
                $text .= "{$indent}  }\n";
            }
        }
        if ($about['params'] !== [] || $about['returns'] !== null) {
            $text .= "\n{$indent}  - Parameters [" . count($about['params']) . "] {\n";
            foreach (array_keys($about['params']) as $index) {
                $text .= "{$indent}    " . $this->writeParameter($target, $index) . "\n";
            }
            $text .= "{$indent}  }\n";
        }
        if ($about['returns'] !== null) {
            $text .= "{$indent}  - Return [ " . $this->writeType($about['returns']) . " ]\n";
        }
        return $text . "{$indent}}\n";
    }

    /** The method __invoke() of a closure, which PHP makes as if it was one of its own. */
    public function writeInvoke(?Lambda $closure): string
    {
        $about = $this->reflector->describeFunction(['invoke', $closure]) ?? throw new \LogicException('It has no function');
        $text = 'Method [ <internal> public method ' . ($about['byRef'] ? '&' : '') . "__invoke ] {\n";
        if ($about['params'] !== [] || $about['returns'] !== null) {
            $text .= "\n  - Parameters [" . count($about['params']) . "] {\n";
            foreach ($about['params'] as $index => $param) {
                $text .= "    {$this->writeInvoked($param, $index)}\n";
            }
            $text .= "  }\n";
        }
        return $text . ($about['returns'] === null ? '' : '  - Return [ ' . $this->writeType($about['returns']) . " ]\n") . "}\n";
    }

    /** @param array<string, mixed> $param a parameter of __invoke() */
    private function writeInvoked(array $param, int $index): string
    {
        return "Parameter #{$index} [ <" . ($param['isOptional'] ? 'optional' : 'required') . '> ' . ($param['type'] === null ? '' : $this->writeType($param['type']) . ' ') . ($param['byRef'] ? '&' : '')
            . ($param['isVariadic'] ? '...' : '') . "\${$param['name']}" . ($param['isOptional'] && !$param['isVariadic'] ? ' = <default>' : '') . ' ]';
    }

    /** @param list<mixed> $target of its function */
    public function writeParameter(array $target, int $index): string
    {
        if ($target[0] === 'invoke') {
            return $this->writeInvoked($this->reflector->describeFunction($target)['params'][$index], $index);
        }
        $function = $this->reflector->findFunction($target);
        $host = $this->reflector->findHostFunction($target) ?? ($function === null ? $this->reflector->findEnumMethod($target[2]) : null);
        if ($host !== null) {
            return (string) $host->getParameters()[$index];
        }
        $about = $this->reflector->describeFunction($target)['params'][$index];
        $default = $function->params[$index]->default;
        $type = $about['type'];
        $written = $type === null ? '' : ($type['kind'] === 'named' && strtolower($type['name']) === 'iterable' ? 'Traversable|array' . ($type['isNullable'] ? '|null' : '') : $this->writeType($type)) . ' ';
        return "Parameter #{$index} [ <" . ($about['isOptional'] ? 'optional' : 'required') . '> ' . $written
            . ($about['byRef'] ? '&' : '') . ($about['isVariadic'] ? '...' : '') . "\${$about['name']}"
            . ($default !== null && $about['isOptional'] ? ' = ' . $this->writeDefault($default, $function->class, $function, true) : '') . ' ]';
    }

    public function writeProperty(string $class, string $name, string $indent = ''): string
    {
        $about = $this->reflector->describeProperty($class, $name) ?? throw new \LogicException($name);
        $def = $this->interpreter->need($class)->properties[$name] ?? null;
        $host = $def === null ? null : $this->findHost($def->class);
        if ($host !== null) {
            return $host->hasProperty($name) ? $indent . $host->getProperty($name) : throw $this->interpreter->unsupported("Writing {$class}::\${$name} as text is not modelled");
        }
        $text = ($about['doc'] === false ? '' : "{$indent}{$about['doc']}\n") . "{$indent}Property [ " . ($about['isAbstract'] ? 'abstract ' : '') . ($about['isFinal'] ? 'final ' : '') . "{$about['visibility']} ";
        $text .= $about['writeVisibility'] === $about['visibility'] ? '' : "{$about['writeVisibility']}(set) ";
        $text .= ($about['isStatic'] ? 'static ' : '') . ($about['isReadonly'] ? 'readonly ' : '') . ($about['isVirtual'] && PHP_VERSION_ID >= 80500 ? 'virtual ' : '');
        $text .= ($about['type'] === null ? '' : $this->writeType($about['type']) . ' ') . "\${$name}";
        if ($def?->default !== null && !$def->isStatic && $this->interpreter->isCommandLine && $this->interpreter->hasDefaults($this->interpreter->need($class)) && !$this->isKnown($def->default, $def->class, false)) {
            $text .= ' = ' . $this->writeScalar($this->interpreter->getDefaults($this->interpreter->need($class))[$name] ?? null);
        } elseif ($def?->default !== null) {
            $text .= ' = ' . $this->writeDefault($def->default, $def->class, null);
        } elseif ($def !== null && $def->type === null && !$about['isVirtual']) {
            $text .= ' = NULL';
        }
        if ($about['hooks'] !== [] && PHP_VERSION_ID >= 80500) {
            $text .= ' { ';
            foreach (array_intersect(['get', 'set'], $about['hooks']) as $hook) {
                $node = $def?->hooks[$hook]->node;
                $text .= ($node instanceof Node\PropertyHook && $node->isFinal() ? 'final ' : '') . "{$hook}; ";
            }
            $text .= '}';
        }
        return "{$text} ]\n";
    }

    public function writeClassConstant(ClassDef $class, string $name, string $indent = ''): string
    {
        $about = $this->reflector->describeConstant($class->name, $name) ?? throw new \LogicException($name);
        $value = $this->interpreter->classConstant($class, $name);
        $type = $about['type'] === null ? self::nameType($value) : $this->writeType($about['type']);
        return ($about['doc'] === false ? '' : "{$about['doc']}\n{$indent}") . 'Constant [ ' . ($about['isFinal'] ? 'final ' : '') . "{$about['visibility']} {$type} {$name} ] { " . $this->writeValue($value) . " }\n";
    }

    public function writeConstant(string $name, mixed $value, bool $isPersistent, bool $isDeprecated): string
    {
        $flags = implode(', ', array_keys(array_filter(['persistent' => $isPersistent, 'deprecated' => $isDeprecated])));
        return 'Constant [ ' . ($flags === '' ? '' : "<{$flags}> ") . self::nameType($value) . " {$name} ] { " . $this->writeValue($value) . " }\n";
    }

    private static function nameType(mixed $value): string
    {
        return is_bool($value) ? 'bool' : Types::nameOf($value);
    }

    private function writeValue(mixed $value): string
    {
        return match (true) {
            is_array($value) => 'Array',
            $value instanceof Obj => 'Object',
            is_bool($value) && PHP_VERSION_ID >= 80600 => $value ? 'true' : 'false',
            is_float($value) && is_nan($value) => 'NAN',
            default => (string) $value,
        };
    }

    /** @param list<Node\Arg> $args */
    public function writeAttribute(string $name, array $args, ?ClassDef $class, ?FunctionDef $function): string
    {
        $text = "Attribute [ {$name} ]";
        if ($args === []) {
            return "{$text}\n";
        }
        $text .= " {\n  - Arguments [" . count($args) . "] {\n";
        foreach ($args as $index => $arg) {
            $text .= "    Argument #{$index} [ " . ($arg->name === null ? '' : "{$arg->name} = ") . $this->writeDefault($arg->value, $class, $function) . " ]\n";
        }
        return "{$text}  }\n}\n";
    }

    /** @param array<string, mixed> $type as Reflector::describeType() has it */
    public function writeType(array $type): string
    {
        return match ($type['kind']) {
            'named' => ($type['isNullable'] && !in_array($type['name'], ['mixed', 'null'], true) ? '?' : '') . $type['name'],
            'union' => implode('|', array_map(fn (array $one) => $one['kind'] === 'intersection' ? "({$this->writeType($one)})" : $this->writeType($one), $type['types'])),
            default => implode('&', array_map($this->writeType(...), $type['types'])),
        };
    }

    // Default values: what PHP knows when it compiles the file is written as a value, and all else as code

    /** @param bool $isParam whether it is the default of a parameter, where PHP keeps the names of its constants */
    private function writeDefault(Expr $e, ?ClassDef $class, ?FunctionDef $function, bool $isParam = false): string
    {
        $isKnown = fn (Expr $part) => $this->isKnown($part, $class, $isParam);
        if ($isParam && $class !== null && $function?->node instanceof Stmt\ClassMethod && !in_array($function->node, $class->node->stmts, true) && ($trait = $this->findTrait($class, $function->node)) !== null) {
            return $this->writeDefault($e, $trait, $function, true);
        }
        if ($isParam && $e instanceof Expr\ClassConstFetch && $e->class instanceof Node\Name && $e->name instanceof Node\Identifier && strtolower($e->name->toString()) !== 'class') {
            return AssertText::nameOfClass($e->class) . "::{$e->name}";
        }
        if ($isKnown($e)) {
            return $this->writeScalar($this->evaluate($e, $class, $function));
        }
        $fold = fn (Expr $part) => $isKnown($part) ? BuilderHelpers::normalizeValue($this->evaluate($part, $class, $function)) : null;
        $traverser = new NodeTraverser(new class($fold) extends NodeVisitorAbstract {
            public function __construct(private readonly \Closure $fold)
            {
            }

            public function enterNode(Node $node): Node|int|null
            {
                if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                $isPlain = $node instanceof Scalar || ($node instanceof Expr\ConstFetch && in_array($node->name->toLowerString(), ['null', 'true', 'false'], true));
                return $node instanceof Expr && !$isPlain ? ($this->fold)($node) : null;
            }
        });
        [$copy] = $traverser->traverse((new NodeTraverser(new CloningVisitor()))->traverse([$e]));
        $name = static fn (Expr\Closure|Expr\ArrowFunction $closure) => 'Closure(' . Interpreter::nameClosure($closure, $function ?? new FunctionDef('', $closure, [], null, [], $class->file ?? '', false, false)) . ')';
        return AssertText::writeExpression($copy instanceof Expr ? $copy : $e, $name) ?? throw $this->interpreter->unsupported('Writing this value as text is not modelled');
    }

    private function evaluate(Expr $e, ?ClassDef $class, ?FunctionDef $function): mixed
    {
        return $class !== null ? $this->interpreter->evaluateConstant($e, $class) : $this->interpreter->evaluateIn($e, $function ?? throw new \LogicException('It is nowhere'));
    }

    /** The trait that a method of a class was written in. */
    private function findTrait(ClassDef $class, Stmt\ClassMethod $method): ?ClassDef
    {
        foreach ($class->traits as $name) {
            $trait = $this->interpreter->need($name);
            if (in_array($method, $trait->node->stmts, true)) {
                return $trait;
            }
        }
        return null;
    }

    /** Whether a class or one of its parents has a property of that name, also a private one. */
    private function hasProperty(ClassDef $class, string $name): bool
    {
        for ($at = $class; $at !== null; $at = $at->parent) {
            if (isset($at->properties[$name])) {
                return true;
            }
        }
        return false;
    }

    /** Whether PHP works out a value when it compiles it. */
    public function isKnown(?Expr $e, ?ClassDef $class, bool $isParam): bool
    {
        $isKnown = fn (?Expr $part) => $this->isKnown($part, $class, $isParam);
        if ($e instanceof Expr\Array_) {
            foreach ($e->items as $item) {
                if (!$isKnown($item->key) || !$isKnown($item->value)) {
                    return false;
                }
            }
            return true;
        }
        return match (true) {
            $e === null => true,
            $e instanceof Scalar\InterpolatedString => false,
            $e instanceof Scalar => !$e instanceof Scalar\MagicConst\Class_ || !$class?->node instanceof Stmt\Trait_,
            $e instanceof Expr\ConstFetch => in_array($e->name->toLowerString(), ['null', 'true', 'false'], true) || (!$isParam && $this->isOfPhp($e->name)),
            $e instanceof Expr\UnaryMinus, $e instanceof Expr\UnaryPlus, $e instanceof Expr\BooleanNot, $e instanceof Expr\BitwiseNot => $isKnown($e->expr),
            $e instanceof BinaryOp => $isKnown($e->left) && $isKnown($e->right),
            $e instanceof Expr\Ternary => $isKnown($e->cond) && $isKnown($e->if) && $isKnown($e->else),
            $e instanceof Expr\ArrayDimFetch => $isKnown($e->var) && $e->dim !== null && $isKnown($e->dim),
            $e instanceof Expr\ClassConstFetch => $e->class instanceof Node\Name && $e->name instanceof Node\Identifier && $this->isKnownConstant($e, $e->class, $e->name->toString(), $class, $isParam),
            default => false,
        };
    }

    private function isOfPhp(Node\Name $name): bool
    {
        $isSure = $name instanceof Node\Name\FullyQualified || $name->getAttribute('namespacedName') === null;
        return $isSure && HostNames::hasConstant($name->toString()) && !array_key_exists($name->toString(), $this->interpreter->defined) && !in_array($name->toString(), ['STDIN', 'STDOUT', 'STDERR'], true);
    }

    /** Whether PHP knows a class constant by the time it compiles this: it is written above, in the same file. */
    private function isKnownConstant(Expr\ClassConstFetch $e, Node\Name $name, string $constant, ?ClassDef $class, bool $isParam): bool
    {
        $isSelf = $name->toLowerString() === 'self';
        if (($name->isSpecialClassName() && !$isSelf) || ($isSelf && ($class === null || $class->node instanceof Stmt\Trait_))) {
            return false;
        }
        if (strtolower($constant) === 'class') {
            return true;
        }
        $of = $isSelf ? $class : ($isParam ? null : $this->interpreter->program->find($name->toString()));
        if ($isParam || $of === null || !isset($of->constants[$constant])) {
            return false;
        }
        [$value, $owner, $node] = $of->constants[$constant];
        return $owner === $of && $class !== null && $of->file === $class->file && !$of->node instanceof Stmt\Trait_ && $node->getStartFilePos() < $e->getStartFilePos() && $node->getEndFilePos() < $e->getStartFilePos() && $this->isKnown($value, $of, false);
    }

    public function writeScalar(mixed $value): string
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = ($isList ? '' : (is_int($key) ? $key : "'" . self::escape($key) . "'") . ' => ') . $this->writeScalar($item);
            }
            return '[' . implode(', ', $items) . ']';
        }
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => preg_match('/^-?\d+$/', (string) $value) === 1 ? "{$value}.0" : (string) $value,
            is_string($value) => "'" . self::escape($value) . "'",
            $value instanceof Obj && isset($value->props['name']) && $this->interpreter->classOf($value)->isEnum() => "{$value->class}::{$value->props['name']}",
            $value instanceof Obj => 'object(' . $value->class . ')',
            default => (string) $value,
        };
    }

    private static function escape(string $text): string
    {
        return (string) preg_replace_callback('/[\x00-\x1f\\\\\x7f-\xff]/', static fn (array $match) => match ($match[0]) {
            "\n" => '\n', "\r" => '\r', "\t" => '\t', "\f" => '\f', "\v" => '\v', '\\' => '\\\\', "\e" => '\e',
            default => sprintf('\x%02X', ord($match[0])),
        }, $text);
    }
}
