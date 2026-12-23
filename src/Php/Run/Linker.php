<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * What PHP checks when a class is declared, for a program on the command line: its traits, what it inherits and
 * implements, and the types of all that. A class exists once this is done, and the program ends where PHP refuses it.
 */
final class Linker
{
    private const int SUCCESS = 0;
    private const int WARNING = 1;
    private const int UNRESOLVED = 2;
    private const int ERROR = 3;

    private const int NULL = 1;
    private const int BOOL = 6;
    private const int ARRAY = 64;
    private const int OBJECT = 128;
    private const int CALLABLE = 256;
    private const int STATIC = 512;
    private const int NEVER = 2048;
    private const int MIXED = 4351;
    private const array MASKS = ['null' => 1, 'false' => 2, 'true' => 4, 'bool' => 6, 'int' => 8, 'float' => 16, 'string' => 32, 'array' => 64, 'object' => 128, 'callable' => 256, 'static' => 512, 'void' => 1024, 'never' => 2048, 'iterable' => 64, 'mixed' => 4351];
    /** In the order in which PHP writes them. */
    private const array NAMES = ['static' => 512, 'callable' => 256, 'object' => 128, 'array' => 64, 'string' => 32, 'int' => 8, 'float' => 16, 'bool' => 6, 'false' => 2, 'true' => 4, 'void' => 1024, 'never' => 2048];

    /** @var array<string, array{name: string, node: Stmt\ClassLike, class: ?ClassDef}> the classes whose declaration is not done, by lowercase name */
    private array $pending = [];
    /** @var array<string, true> those of them that something else already relied on */
    private array $used = [];
    /** @var array<string, string> classes that a check needs and that do not exist yet */
    private array $delayed = [];
    /** @var array<string, list<\Closure(): void>> what is left to check, by class */
    private array $obligations = [];
    /** @var list<array{int, string, string, int}> what PHP only warns about in the class that is checked now */
    private array $notes = [];
    /** @var \WeakMap<FunctionDef, array<string, mixed>> */
    private \WeakMap $signatures;
    /** The class at hand, as its errors name the place. */
    private ClassDef $class;

    public function __construct(private readonly Interpreter $interpreter, private readonly Program $program)
    {
        $this->signatures = new \WeakMap();
    }

    public function isPending(string $name): bool
    {
        return isset($this->pending[strtolower(ltrim($name, '\\'))]);
    }

    public function findPending(string $name): ?Stmt\ClassLike
    {
        return $this->pending[strtolower($name)]['node'] ?? null;
    }

    /**
     * Declares the classes that PHP already knows when a file begins to run: those that need nothing but a class that is there.
     *
     * @param array<Stmt> $statements
     * @param list<string> $said what PHP said when it compiled the file
     * @return array<int, true> the declarations that are done, by object id
     */
    public function hoist(array $statements, string $file, array $said): array
    {
        $done = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                $done += $this->hoist($statement->stmts, $file, $said);
            }
            if (!$statement instanceof Stmt\ClassLike || !$this->isSimple($statement)) {
                continue;
            }
            $name = $statement->namespacedName?->toString() ?? '';
            if ($this->isTaken($name)) {
                continue;
            }
            if ($statement instanceof Stmt\Class_ && $statement->extends !== null) {
                $parent = $this->isPending($statement->extends->toString()) ? null : $this->program->find($statement->extends->toString());
                if ($parent === null || $parent->isEnum() || !$this->canBind($name, $statement, $file, $parent)) {
                    continue;
                }
            }
            $done[spl_object_id($statement)] = true;
            $this->link($name, $statement, $file, $said);
        }
        return $done;
    }

    private function isSimple(Stmt\ClassLike $node): bool
    {
        if ($node instanceof Stmt\Enum_ || $node->getTraitUses() !== [] || ($node instanceof Stmt\Class_ && $node->implements !== []) || ($node instanceof Stmt\Interface_ && $node->extends !== [])) {
            return false;
        }
        if (!$node instanceof Stmt\Trait_ && $node->getMethod('__toString') !== null) {
            return false;
        }
        foreach ($node->getProperties() as $property) {
            foreach ($property->hooks as $hook) {
                if ($hook->params !== [] && $hook->params[0]->type !== null) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Whether nothing is missing that the checks of a class need. */
    private function canBind(string $name, Stmt\Class_ $node, string $file, ClassDef $parent): bool
    {
        [$delayed, $pending] = [$this->delayed, $this->pending];
        $this->pending[strtolower($name)] = ['name' => $name, 'node' => $node, 'class' => null];
        $class = $this->program->build($name, $node, $file);
        foreach ($parent->methods as $key => $method) {
            $own = $class->methods[$key] ?? null;
            if ($own !== null && $own->class === $class && ($method->visibility !== 'private' || $this->isAbstract($method)) && ($key !== '__construct' || $this->findRoot($method, $parent) !== null)) {
                $found = $this->checkMethod($own, $name, $this->findRoot($method, $parent) ?? $method);
                if ($found === self::UNRESOLVED || $found === self::ERROR) {
                    break;
                }
            }
        }
        $found ??= self::SUCCESS;
        foreach ($found === self::SUCCESS || $found === self::WARNING ? $parent->properties : [] as $key => $property) {
            $own = $class->properties[$key] ?? null;
            if ($own !== null && $own->class === $class && $property->visibility !== 'private' && $property->type !== null && $own->type !== null) {
                $found = $this->checkTypes($own->type, $class, $property->type, $property->class, $this->getVariance($property));
                if ($found !== self::SUCCESS) {
                    break;
                }
            }
        }
        foreach ($found === self::SUCCESS || $found === self::WARNING ? $parent->constants : [] as $key => [, $of, $constant]) {
            $own = $class->constants[$key] ?? null;
            if ($own !== null && $own[1] === $class && $own[2]->type !== null && $constant->type !== null && ($constant->flags & Modifiers::PRIVATE) === 0) {
                $found = $this->isSubtype($own[2]->type, $class, $constant->type, $of);
                if ($found !== self::SUCCESS) {
                    break;
                }
            }
        }
        [$this->delayed, $this->pending] = [$delayed, $pending];
        return $found !== self::UNRESOLVED;
    }

    private function isTaken(string $name): bool
    {
        $found = $this->program->find($name);
        return isset($this->pending[strtolower($name)]) || ($found !== null && !$found->isStub) || Program::isOfPhp($name);
    }

    /** Declares a class where the program gets to it. */
    public function declare(string $name, Stmt\ClassLike $node, string $file): ClassDef
    {
        if ($node->name !== null && $this->isTaken($name)) {
            $old = $this->program->find($name);
            $kind = $old === null ? 'class' : strtolower($this->kindOf($old));
            if (PHP_VERSION_ID < 80400) {
                $this->interpreter->fail("Cannot declare {$kind} " . ($old->name ?? $name) . ', because the name is already in use', $file, self::lineOf($node));
            }
            $this->interpreter->fail("Cannot redeclare {$kind} " . ($old->name ?? $name) . ($old === null || $old->isStub ? '' : " (previously declared in " . Interpreter::showFile($old->file) . ':' . self::lineOf($old->node) . ')'), $file, self::lineOf($node));
        }
        return $this->link($name, $node, $file, []);
    }

    private static function lineOf(Stmt\ClassLike $node): int
    {
        return $node->name?->getStartLine() ?? $node->getStartLine();
    }

    private function kindOf(ClassDef $class): string
    {
        return match (true) {
            $class->node instanceof Stmt\Interface_ => 'Interface',
            $class->node instanceof Stmt\Trait_ => 'Trait',
            $class->node instanceof Stmt\Enum_ => 'Enum',
            default => 'Class',
        };
    }

    private function fail(string $message, ?FunctionDef $at = null, int $level = E_COMPILE_ERROR): never
    {
        if ($level === E_CORE_ERROR) {
            $this->interpreter->fail($message, 'Unknown', 0, $level);
        }
        $this->interpreter->fail($message, $at->file ?? $this->class->file, $at?->getLine() ?? self::lineOf($this->class->node), $level);
    }

    /** A class that another one is made of: PHP takes one whose own checks are not done yet. */
    private function fetch(Node\Name $name, string $kind): ClassDef
    {
        $key = $name->toLowerString();
        if (isset($this->pending[$key])) {
            $class = $kind === 'Trait' ? null : $this->pending[$key]['class'];
            if ($class !== null) {
                $this->used[$key] = true;
            }
        } else {
            $class = $this->interpreter->findClass($name->toString());
        }
        if ($class === null && Program::isOfPhp($name->toString())) {
            throw $this->interpreter->unsupported("{$name->toString()} of PHP is not modelled");
        }
        return $class ?? throw $this->interpreter->error('Error', "{$kind} \"{$name->toString()}\" not found");
    }

    /** @param list<string> $said */
    private function link(string $name, Stmt\ClassLike $node, string $file, array $said): ClassDef
    {
        $key = strtolower($name);
        $this->pending[$key] = ['name' => $name, 'node' => $node, 'class' => null];
        $saved = [$this->class ?? null, $this->notes];
        $this->notes = [];
        try {
            try {
                $parent = $node instanceof Stmt\Class_ && $node->extends !== null ? $this->fetch($node->extends, 'Class') : null;
                $traits = $this->fetchTraits($node, $name, $file);
                $interfaces = [];
                foreach ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_ ? $node->implements : ($node instanceof Stmt\Interface_ ? $node->extends : []) as $one) {
                    $interfaces[] = $this->fetch($one, 'Interface');
                }
            } catch (Thrown $thrown) {
                if (isset($this->used[$key])) {
                    $this->interpreter->fail("During inheritance of {$name} with variance dependencies: Uncaught " . $this->interpreter->callMethod($thrown->object, '__toString'), (string) $thrown->object->props['file'], (int) $thrown->object->props['line']);
                }
                throw $thrown;
            }
            unset($this->used[$key]);
            if ($parent !== null) {
                $this->class = new ClassDef($name, $name, $file, $node, null, false, false);
                $this->checkParent($node, $parent);
            }
            $this->class = new ClassDef($name, $name, $file, $node, null, false, false);
            foreach ($interfaces as $index => $interface) {
                if (!$interface->node instanceof Stmt\Interface_) {
                    // The checks of traits come first, but there is no class to make them with.
                    $this->fail("{$name} cannot implement {$interface->name} - it is not an interface");
                }
            }
            $class = $this->program->build($name, $node, $file);
            $this->class = $class;
            $this->pending[$key]['class'] = $this->program->nearly[$key] = $class;
            $this->check($class, $parent, $traits, $interfaces);
            if (isset($this->obligations[$key])) {
                $this->loadDelayed($name);
                $this->resolve($key);
            } else {
                $this->checkOverride($class);
            }
            unset($this->pending[$key], $this->program->nearly[$key]);
            $this->program->declare($name, $class);
            $notes = $this->notes;
        } finally {
            unset($this->pending[$key], $this->program->nearly[$key], $this->obligations[$key]);
            [$before, $this->notes] = $saved;
            if ($before !== null) {
                $this->class = $before;
            }
        }
        foreach ($notes as [$level, $message, $where, $line]) {
            if (!in_array($message, $said, true)) {
                $this->interpreter->say($level, $message, $where, $line);
            }
        }
        return $class;
    }

    /** @return list<ClassDef> */
    private function fetchTraits(Stmt\ClassLike $node, string $name, string $file): array
    {
        $traits = [];
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $one) {
                $trait = $this->fetch($one, 'Trait');
                if (!$trait->node instanceof Stmt\Trait_) {
                    $message = "{$name} cannot use {$trait->name} - it is not a trait";
                    throw PHP_VERSION_ID < 80500 ? $this->interpreter->fail($message, $file, self::lineOf($node)) : $this->interpreter->error('Error', $message);
                }
                $this->interpreter->tellTraitUse($trait, $name);
                $traits[strtolower($trait->name)] ??= $trait;
            }
        }
        return array_values($traits);
    }

    private function checkParent(Stmt\ClassLike $node, ClassDef $parent): void
    {
        $name = $this->class->name;
        $isFinal = $parent->node instanceof Stmt\Class_ && $parent->node->isFinal();
        if ($parent->isEnum()) {
            $this->fail(PHP_VERSION_ID < 80500 ? "Class {$name} cannot extend final class {$parent->name}" : "Class {$name} cannot extend enum {$parent->name}");
        }
        if ($isFinal || ($parent->isStub && class_exists($parent->name, false) && (new \ReflectionClass($parent->name))->isFinal())) {
            $this->fail("Class {$name} cannot extend final class {$parent->name}");
        }
        if (!$parent->node instanceof Stmt\Class_) {
            $this->fail("Class {$name} cannot extend " . strtolower($this->kindOf($parent)) . " {$parent->name}");
        }
        $isReadonly = $node instanceof Stmt\Class_ && $node->isReadonly();
        if ($isReadonly !== $parent->node->isReadonly()) {
            $this->fail(($isReadonly ? 'Readonly' : 'Non-readonly') . " class {$name} cannot extend " . ($isReadonly ? 'non-readonly' : 'readonly') . " class {$parent->name}");
        }
    }

    /**
     * @param list<ClassDef> $traits
     * @param list<ClassDef> $interfaces
     */
    private function check(ClassDef $class, ?ClassDef $parent, array $traits, array $interfaces): void
    {
        $key = strtolower($class->name);
        $methods = [];
        foreach ($class->node->getMethods() as $node) {
            $method = $class->methods[$node->name->toLowerString()] ?? null;
            if ($method !== null) {
                $methods[$node->name->toLowerString()] = self::entry($method, $class, $this->has($node->attrGroups, 'override'));
            }
        }
        $constants = [];
        foreach ($class->node->getConstants() as $node) {
            foreach ($node->consts as $constant) {
                $constants[$constant->name->toString()] = [$constant->value, $class, $node];
            }
        }
        $cases = $class->isEnum() ? $class->cases : [];
        $hasAbstract = false;
        if ($traits !== []) {
            [$excluded, $aliases] = $this->readAdaptations($class, $traits);
            $this->addTraitMethods($class, $traits, $excluded, $aliases, $methods, false, $hasAbstract);
            $this->addTraitConstants($class, $traits, $constants, $cases);
            $this->checkTraitProperties($class, $traits);
            $this->own($class, $methods);
            unset($entry);
        }
        if ($parent !== null) {
            if (isset($this->obligations[strtolower($parent->name)])) {
                $this->obligations[$key][] = fn () => $this->resolve(strtolower($parent->name));
            }
            foreach ($parent->properties as $name => $property) {
                $this->inheritProperty($class, $name, $property);
            }
            $this->checkHooked($class);
            foreach ($parent->constants as $name => $constant) {
                if (isset($constants[$name])) {
                    $this->checkConstant($class, $name, $constants[$name], $constant);
                } elseif (($constant[2]->flags & Modifiers::PRIVATE) === 0) {
                    $constants[$name] = $constant;
                }
            }
            foreach ($parent->methods as $name => $method) {
                if (isset($methods[$name])) {
                    $this->inheritMethod($class, $methods[$name], $method, $parent);
                } else {
                    $methods[$name] = self::entry($method, $method->class ?? $parent, false);
                }
            }
            $constructor = $parent->getMethod('__construct');
            if ($constructor !== null && $this->isFinal($constructor) && $methods['__construct']['method']->class === $class) {
                $this->fail("Cannot override final {$parent->name}::__construct() with {$class->name}::__construct()");
            }
        } else {
            $this->checkHooked($class);
        }
        if ($hasAbstract) {
            $this->addTraitMethods($class, $traits, $excluded ?? [], $aliases ?? [], $methods, true, $hasAbstract);
            foreach ($methods as &$entry) {
                if ($entry['scope']->node instanceof Stmt\Trait_) {
                    $entry['scope'] = $class;
                }
            }
            unset($entry);
            $this->own($class, $methods);
        }
        $this->implement($class, $parent, $interfaces, $methods, $constants);
        if (!$class->node instanceof Stmt\Interface_ && !$class->node instanceof Stmt\Trait_) {
            $this->checkAbstract($class, $methods);
        }
        if ($class->isEnum()) {
            $this->checkEnum($class, $methods);
        }
        $this->checkSetTypes($class);
        $this->overriding = $methods;
    }

    /** @var array<string, array{method: FunctionDef, scope: ClassDef, override: bool}> the methods of the class that was checked last */
    private array $overriding = [];
    /** @var array<string, true> its properties and hooks for which #[\Override] is right */
    private array $overridden = [];

    /** @return array{method: FunctionDef, scope: ClassDef, override: bool, name: string, visibility: string} */
    private static function entry(FunctionDef $method, ClassDef $scope, bool $overrides): array
    {
        return ['method' => $method, 'scope' => $scope, 'override' => $overrides, 'name' => $method->name, 'visibility' => $method->visibility];
    }

    /** @param array<Node\AttributeGroup> $groups */
    private function has(array $groups, string $name): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->toLowerString() === $name) {
                    return true;
                }
            }
        }
        return false;
    }

    private function isAbstract(FunctionDef $method): bool
    {
        return $method->body === null && ($method->node instanceof Stmt\ClassMethod || $method->node instanceof Node\PropertyHook) && !($method->class?->isStub === true && !$method->class->isAbstract());
    }

    private function isFinal(FunctionDef $method): bool
    {
        return $method->isFinal || ($method->node instanceof Stmt\ClassMethod && $method->node->isFinal()) || ($method->node instanceof Node\PropertyHook && $method->node->isFinal())
            || ($method->class?->isStub === true && method_exists($method->class->name, $method->name) && (new \ReflectionMethod($method->class->name, $method->name))->isFinal());
    }

    // Traits

    /**
     * @param list<ClassDef> $traits
     * @return array{array<string, array<string, true>>, list<array{Stmt\TraitUseAdaptation\Alias, ClassDef}>} the methods that are left out, by trait, and the aliases with their traits
     */
    private function readAdaptations(ClassDef $class, array $traits): array
    {
        $excluded = [];
        $aliases = [];
        $all = array_merge(...array_map(static fn (Stmt\TraitUse $use) => $use->adaptations, $class->node->getTraitUses()));
        foreach ($all as $one) {
            if (!$one instanceof Stmt\TraitUseAdaptation\Precedence || $one->trait === null) {
                continue;
            }
            $trait = $this->findTrait($class, $traits, $one->trait);
            $method = $one->method->toLowerString();
            if (!isset($trait->methods[$method])) {
                $this->fail("A precedence rule was defined for {$trait->name}::{$one->method} but this method does not exist");
            }
            foreach ($one->insteadof as $name) {
                $other = $this->findTrait($class, $traits, $name);
                if (isset($excluded[strtolower($other->name)][$method])) {
                    $this->fail("Failed to evaluate a trait precedence ({$one->method}). Method of trait {$other->name} was defined to be excluded multiple times");
                }
                $excluded[strtolower($other->name)][$method] = true;
                if ($other === $trait) {
                    $this->fail("Inconsistent insteadof definition. The method {$one->method} is to be used from {$trait->name}, but {$trait->name} is also on the exclude list");
                }
            }
        }
        foreach ($all as $one) {
            if (!$one instanceof Stmt\TraitUseAdaptation\Alias) {
                continue;
            }
            $method = $one->method->toLowerString();
            if ($one->trait !== null) {
                $trait = $this->findTrait($class, $traits, $one->trait);
                if (!isset($trait->methods[$method])) {
                    $this->fail("An alias was defined for {$trait->name}::{$one->method} but this method does not exist");
                }
                $aliases[] = [$one, $trait];
                continue;
            }
            $trait = null;
            foreach ($traits as $other) {
                if (isset($other->methods[$method])) {
                    if ($trait !== null) {
                        $this->fail("An alias was defined for method {$one->method}(), which exists in both {$trait->name} and {$other->name}. Use {$trait->name}::{$one->method} or {$other->name}::{$one->method} to resolve the ambiguity");
                    }
                    $trait = $other;
                }
            }
            if ($trait === null) {
                $this->fail($one->newName !== null ? "An alias ({$one->newName}) was defined for method {$one->method}(), but this method does not exist" : "The modifiers of the trait method {$one->method}() are changed, but this method does not exist. Error");
            }
            $aliases[] = [$one, $trait];
        }
        return [$excluded, $aliases];
    }

    /** @param list<ClassDef> $traits */
    private function findTrait(ClassDef $class, array $traits, Node\Name $name): ClassDef
    {
        $trait = $this->isPending($name->toString()) ? null : $this->program->find($name->toString());
        if ($trait === null) {
            $this->fail("Could not find trait {$name->toString()}");
        }
        if (!$trait->node instanceof Stmt\Trait_) {
            $this->fail("Class {$trait->name} is not a trait, Only traits may be used in 'as' and 'insteadof' statements");
        }
        if (!in_array($trait, $traits, true)) {
            $this->fail("Required Trait {$trait->name} wasn't added to {$class->name}");
        }
        return $trait;
    }

    /**
     * @param list<ClassDef> $traits
     * @param array<string, array<string, true>> $excluded
     * @param list<array{Stmt\TraitUseAdaptation\Alias, ClassDef}> $aliases
     * @param array<string, array<string, mixed>> $methods
     */
    private function addTraitMethods(ClassDef $class, array $traits, array $excluded, array $aliases, array &$methods, bool $isAbstract, bool &$hasAbstract): void
    {
        foreach ($traits as $trait) {
            foreach ($trait->methods as $key => $method) {
                $hasAbstract = $hasAbstract || $this->isAbstract($method);
                if ($this->isAbstract($method) !== $isAbstract) {
                    continue;
                }
                $overrides = $method->node instanceof Stmt\ClassMethod && $this->has($method->node->attrGroups, 'override');
                $wasFinal = $this->isFinal($method);
                foreach ($aliases as [$alias, $of]) {
                    if ($alias->newName !== null && $of === $trait && $alias->method->toLowerString() === $key) {
                        $visibility = self::changeVisibility($alias, $method);
                        $this->checkPrivateFinal($wasFinal, $alias, $visibility, $alias->newName->toString());
                        $this->addTraitMethod($class, ['name' => $alias->newName->toString(), 'visibility' => $visibility] + self::entry($method, $trait, $overrides), $methods);
                    }
                }
                if (isset($excluded[strtolower($trait->name)][$key])) {
                    continue;
                }
                $visibility = $method->visibility;
                foreach ($aliases as [$alias, $of]) {
                    if ($alias->newName === null && $of === $trait && $alias->method->toLowerString() === $key) {
                        $visibility = self::changeVisibility($alias, $method);
                        $this->checkPrivateFinal($wasFinal, $alias, $visibility, $key);
                    }
                }
                $this->addTraitMethod($class, ['visibility' => $visibility] + self::entry($method, $trait, $overrides), $methods);
            }
        }
    }

    private static function changeVisibility(Stmt\TraitUseAdaptation\Alias $alias, FunctionDef $method): string
    {
        return match ((int) $alias->newModifier & (Modifiers::PUBLIC | Modifiers::PROTECTED | Modifiers::PRIVATE)) {
            Modifiers::PUBLIC => 'public',
            Modifiers::PROTECTED => 'protected',
            Modifiers::PRIVATE => 'private',
            default => $method->visibility,
        };
    }

    private function checkPrivateFinal(bool $wasFinal, Stmt\TraitUseAdaptation\Alias $alias, string $visibility, string $name): void
    {
        if (!$wasFinal && ((int) $alias->newModifier & Modifiers::FINAL) !== 0 && $visibility === 'private' && strcasecmp($name, '__construct') !== 0) {
            $this->notes[] = [E_WARNING, 'Private methods cannot be final as they are never overridden by other classes', $this->class->file, self::lineOf($this->class->node)];
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $methods
     */
    private function addTraitMethod(ClassDef $class, array $entry, array &$methods): void
    {
        $key = strtolower($entry['name']);
        $method = $entry['method'];
        $existing = $methods[$key] ?? null;
        if ($existing !== null) {
            $isOfTrait = $existing['scope']->node instanceof Stmt\Trait_ && $existing['scope'] !== $class;
            if ($existing['method']->node === $method->node && $existing['visibility'] === $entry['visibility'] && $isOfTrait) {
                return;
            }
            if ($this->isAbstract($method)) {
                $this->checkOver($class, $methods[$key], $isOfTrait ? $class : $existing['scope'], $entry, $class, $method, false);
                return;
            }
            if ($existing['scope'] === $class) {
                return;
            }
            if ($isOfTrait && !$this->isAbstract($existing['method'])) {
                $this->fail("Trait method {$entry['scope']->name}::{$method->name} has not been applied as {$class->name}::{$entry['name']}, because of collision with {$existing['scope']->name}::{$existing['name']}");
            }
        }
        $methods[$key] = $entry;
    }

    /**
     * @param list<ClassDef> $traits
     * @param array<string, array{Expr, ClassDef, Stmt\ClassConst}> $constants
     * @param array<string, Expr|null> $cases
     */
    private function addTraitConstants(ClassDef $class, array $traits, array &$constants, array $cases): void
    {
        foreach ($traits as $index => $trait) {
            foreach ($trait->constants as $name => [$expr, , $node]) {
                if (array_key_exists($name, $cases)) {
                    $this->fail("Cannot use trait {$trait->name}, because {$trait->name}::{$name} conflicts with enum case {$class->name}::{$name}");
                }
                if (!isset($constants[$name])) {
                    $constants[$name] = [$expr, $class, $node];
                    continue;
                }
                [$ownExpr, , $own] = $constants[$name];
                $flags = static fn (Stmt\ClassConst $one) => [$one->flags & Modifiers::FINAL, $one->flags & (Modifiers::PRIVATE | Modifiers::PROTECTED)];
                $isSame = $flags($node) === $flags($own) && ($node->type === null) === ($own->type === null)
                    && ($node->type === null || ($this->isSubtype($own->type, $class, $node->type, $trait) !== self::ERROR && $this->isSubtype($node->type, $trait, $own->type, $class) !== self::ERROR))
                    && $this->interpreter->evaluateConstant($expr, $class) === $this->interpreter->evaluateConstant($ownExpr, $class);
                if (!$isSame) {
                    $first = $class->name;
                    foreach (array_slice($traits, 0, $index) as $other) {
                        if (isset($other->constants[$name])) {
                            $first = $other->name;
                            break;
                        }
                    }
                    $this->fail("{$first} and {$trait->name} define the same constant ({$name}) in the composition of {$class->name}. However, the definition differs and is considered incompatible. Class was composed");
                }
            }
        }
    }

    /** @param list<ClassDef> $traits */
    private function checkTraitProperties(ClassDef $class, array $traits): void
    {
        $known = [];
        foreach ($class->properties as $name => $property) {
            if ($property->class === $class && $this->isWritten($class, $name)) {
                $known[$name] = [$property, $class->name, $class];
            }
        }
        foreach ($traits as $trait) {
            foreach ($trait->properties as $name => $property) {
                if (!isset($known[$name])) {
                    if ($class->node instanceof Stmt\Class_ && $class->node->isReadonly() && !$property->isReadonly) {
                        $this->fail("Readonly class {$class->name} cannot use trait with a non-readonly property {$trait->name}::\${$name}");
                    }
                    $known[$name] = [$property, $trait->name, $trait];
                    continue;
                }
                [$other, $first, $scope] = $known[$name];
                if ($other->hooks !== [] || $property->hooks !== []) {
                    $this->fail("{$first} and {$trait->name} define the same hooked property (\${$name}) in the composition of {$class->name}. Conflict resolution between hooked properties is currently not supported. Class was composed");
                }
                $isSame = $other->visibility === $property->visibility && $other->isStatic === $property->isStatic && $other->isReadonly === $property->isReadonly
                    && ($other->type === null ? $property->type === null : $property->type !== null && $this->checkTypes($other->type, $scope, $property->type, $trait, 0) === self::SUCCESS)
                    && $this->readDefault($other, $class) === $this->readDefault($property, $class);
                if (!$isSame) {
                    $this->fail("{$first} and {$trait->name} define the same property (\${$name}) in the composition of {$class->name}. However, the definition differs and is considered incompatible. Class was composed");
                }
            }
        }
    }

    /** Whether the class itself declares a property, and no trait does it for it. */
    private function isWritten(ClassDef $class, string $name): bool
    {
        foreach ($class->node->getProperties() as $property) {
            foreach ($property->props as $one) {
                if ($one->name->toString() === $name) {
                    return true;
                }
            }
        }
        foreach ($class->node->getMethod('__construct')->params ?? [] as $param) {
            if (($param->flags !== 0 || $param->hooks !== []) && $param->var instanceof Expr\Variable && $param->var->name === $name) {
                return true;
            }
        }
        return false;
    }

    /** @return list<mixed> its first value, or nothing */
    private function readDefault(PropertyDef $property, ClassDef $class): array
    {
        return $property->default === null ? ($property->type === null ? [null] : []) : [$this->interpreter->evaluateConstant($property->default, $class)];
    }

    /**
     * Makes the methods of traits those of the class that uses them.
     *
     * @param array<string, array<string, mixed>> $methods
     */
    private function own(ClassDef $class, array &$methods): void
    {
        foreach ($methods as $key => $entry) {
            $own = $class->methods[$key] ?? null;
            if ($entry['method']->class !== $class && $own !== null && $own->node === $entry['method']->node) {
                $methods[$key]['method'] = $own;
            }
            if ($own?->class === $class) {
                $methods[$key]['scope'] = $class;
            }
        }
    }

    // What a class inherits

    /** The abstract constructor that a constructor implements, or a method itself. */
    private function findRoot(FunctionDef $method, ClassDef $of): ?FunctionDef
    {
        if (strcasecmp($method->name, '__construct') !== 0) {
            return $method;
        }
        if ($this->isAbstract($method)) {
            return $method;
        }
        for ($class = $method->class ?? $of; $class !== null; $class = $class->parent) {
            $one = $class->getMethod('__construct');
            if ($one !== null && $this->isAbstract($one)) {
                return $one;
            }
        }
        foreach ($this->listInterfaces($method->class ?? $of) as $interface) {
            if (isset($interface->methods['__construct'])) {
                return $interface->methods['__construct'];
            }
        }
        return null;
    }

    /** @return array<string, ClassDef> all interfaces of a class */
    private function listInterfaces(ClassDef $class): array
    {
        $found = [];
        foreach ($class->ancestors as $name => $_) {
            $one = $name === strtolower($class->name) ? null : $this->program->find($name) ?? $this->pending[$name]['class'] ?? null;
            if ($one?->node instanceof Stmt\Interface_) {
                $found[$name] = $one;
            }
        }
        return $found;
    }

    /** @param array<string, mixed> $child */
    private function inheritMethod(ClassDef $class, array &$child, FunctionDef $parent, ClassDef $of): void
    {
        $this->checkOver($class, $child, $child['scope'], self::entry($parent, $parent->class ?? $of, false), $parent->class ?? $of, $parent, true);
    }

    /**
     * Checks a method against the one it takes the place of.
     *
     * @param array<string, mixed> $child
     * @param array<string, mixed> $entry
     */
    private function checkOver(ClassDef $class, array &$child, ClassDef $childScope, array $entry, ClassDef $parentScope, FunctionDef $parent, bool $checksVisibility): void
    {
        $isConstructor = strcasecmp($parent->name, '__construct') === 0;
        if ($entry['visibility'] === 'private' && !$this->isAbstract($parent) && !$isConstructor) {
            return;
        }
        $method = $child['method'];
        $shownParent = $entry['scope']->name;
        $shownChild = $this->findSource($child['method'], $child['scope'], $entry['scope'])->name;
        $at = $method->class?->isStub === true ? null : $method;
        if ($this->isFinal($parent)) {
            $this->fail("Cannot override final method {$shownParent}::{$child['name']}()", $at);
        }
        if ($method->isStatic !== $parent->isStatic) {
            $this->fail($method->isStatic ? "Cannot make non static method {$shownParent}::{$child['name']}() static in class {$shownChild}" : "Cannot make static method {$shownParent}::{$child['name']}() non static in class {$shownChild}", $at);
        }
        if ($this->isAbstract($method) && !$this->isAbstract($parent)) {
            $this->fail("Cannot make non abstract method {$shownParent}::{$child['name']}() abstract in class {$shownChild}", $at);
        }
        if ($isConstructor) {
            $root = $this->findRoot($parent, $entry['scope']);
            if ($root === null) {
                return;
            }
            if ($root !== $parent) {
                [$parent, $parentScope] = [$root, $root->class ?? $parentScope];
            }
        }
        $levels = ['public' => 0, 'protected' => 1, 'private' => 2];
        if ($checksVisibility && $levels[$child['visibility']] > $levels[$entry['visibility']]) {
            $this->fail("Access level to {$shownChild}::{$child['name']}() must be {$entry['visibility']} (as in class {$shownParent})" . ($entry['visibility'] === 'public' ? '' : ' or weaker'), $at);
        }
        $found = $this->checkMethod($method, $childScope, $parent, $parentScope);
        if ($found === self::UNRESOLVED) {
            $this->obligations[strtolower($class->name)][] = function () use ($method, $childScope, $parent, $parentScope): void {
                $this->reportMethod($this->checkMethod($method, $childScope, $parent, $parentScope), $method, $childScope, $parent, $parentScope);
            };
        } else {
            $this->reportMethod($found, $method, $childScope, $parent, $parentScope);
        }
        $child['override'] = false;
    }

    private function reportMethod(int $found, FunctionDef $method, ClassDef $scope, FunctionDef $parent, ClassDef $parentScope): void
    {
        if ($found === self::SUCCESS) {
            return;
        }
        [$own, $other] = [$this->showMethod($method, $scope, $parentScope), $this->showMethod($parent, $parentScope)];
        $at = $method->class?->isStub === true ? null : $method;
        if ($found === self::UNRESOLVED) {
            $this->fail("Could not check compatibility between {$own} and {$other}, because class " . ($this->delayed[array_key_first($this->delayed) ?? ''] ?? '') . ' is not available', $at);
        }
        if ($found === self::ERROR) {
            $this->fail("Declaration of {$own} must be compatible with {$other}", $at);
        }
        if (!$method->node instanceof Stmt\ClassMethod || !$this->has($method->node->attrGroups, 'returntypewillchange')) {
            $this->notes[] = [E_DEPRECATED, "Return type of {$own} should either be compatible with {$other}, or the #[\\ReturnTypeWillChange] attribute should be used to temporarily suppress the notice", $method->file, $method->getLine()];
        }
    }

    /** The class that PHP names for a method: before 8.5 it is the trait, while the method is compared with that of a parent. */
    private function findSource(FunctionDef $method, ClassDef $class, ClassDef $parent): ClassDef
    {
        foreach (PHP_VERSION_ID < 80500 && $class === $this->class && !$parent->node instanceof Stmt\Interface_ ? $class->node->getTraitUses() : [] as $use) {
            foreach ($use->traits as $name) {
                $trait = $this->program->find($name->toString());
                foreach ($trait->methods ?? [] as $one) {
                    if ($one->node === $method->node) {
                        return $trait;
                    }
                }
            }
        }
        return $class;
    }

    /** Whether a method can take the place of another one. */
    private function checkMethod(FunctionDef $method, ClassDef|string $scope, FunctionDef $parent, ?ClassDef $parentScope = null): int
    {
        $scope = $scope instanceof ClassDef ? $scope : $method->class ?? $this->class;
        $parentScope ??= $parent->class ?? $this->class;
        [$own, $other] = [$this->readSignature($method), $this->readSignature($parent)];
        if ($other['required'] < $own['required'] || ($other['byRef'] && !$own['byRef'])) {
            return self::ERROR;
        }
        [$ownLast, $otherLast] = [$own['params'][count($own['params']) - 1] ?? null, $other['params'][count($other['params']) - 1] ?? null];
        $isOwnVariadic = $ownLast !== null && $ownLast['variadic'];
        $isOtherVariadic = $otherLast !== null && $otherLast['variadic'];
        if ($isOtherVariadic && !$isOwnVariadic) {
            return self::ERROR;
        }
        $status = self::SUCCESS;
        for ($index = 0; $index < max(count($own['params']), count($other['params'])); $index++) {
            $otherParam = $other['params'][$index] ?? ($isOtherVariadic ? $otherLast : null);
            $param = $own['params'][$index] ?? ($isOwnVariadic ? $ownLast : null);
            if ($otherParam === null) {
                continue;
            }
            if ($param === null) {
                return self::ERROR;
            }
            if ($param['type'] !== null && $param['type']['mask'] !== self::MIXED) {
                if ($otherParam['type'] === null) {
                    return self::ERROR;
                }
                $found = $this->isCovariant($otherParam['type'], $parentScope, $param['type'], $scope);
                if ($found === self::ERROR) {
                    return self::ERROR;
                }
                $status = $found === self::SUCCESS ? $status : self::UNRESOLVED;
            }
            if ($param['byRef'] !== $otherParam['byRef']) {
                return self::ERROR;
            }
        }
        if ($other['return'] !== null) {
            if ($own['return'] === null) {
                return !$other['tentative'] ? self::ERROR : ($status === self::SUCCESS ? self::WARNING : $status);
            }
            $found = $this->isCovariant($own['return'], $scope, $other['return'], $parentScope);
            if ($found !== self::SUCCESS) {
                return $found === self::ERROR && $other['tentative'] ? self::WARNING : $found;
            }
        }
        return $status;
    }

    /** @return array{required: int, byRef: bool, params: list<array<string, mixed>>, return: ?array<string, mixed>, tentative: bool} */
    private function readSignature(FunctionDef $method): array
    {
        if (isset($this->signatures[$method])) {
            return $this->signatures[$method];
        }
        if ($method->class !== null && ($method->class->isStub || HostObjects::isFile($method->class->file)) && !$method->node instanceof Node\PropertyHook && (class_exists($method->class->name) || interface_exists($method->class->name)) && method_exists($method->class->name, $method->name)) {
            return $this->signatures[$method] = $this->readHost(new \ReflectionMethod($method->class->name, $method->name));
        }
        $params = [];
        $required = 0;
        foreach ($method->params as $index => $param) {
            $isNull = $param->default instanceof Expr\ConstFetch && $param->default->name->toLowerString() === 'null';
            $type = $param->type === null ? null : $this->readType($param->type);
            if ($type !== null && $isNull && $type['mask'] !== self::MIXED) {
                $type['mask'] |= self::NULL;
            }
            $params[] = ['name' => $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '', 'type' => $type, 'byRef' => $param->byRef, 'variadic' => $param->variadic, 'default' => $param->default];
            if ($param->default === null && !$param->variadic) {
                $required = $index + 1;
            }
        }
        $return = $method->returnType;
        return $this->signatures[$method] = ['required' => $required, 'byRef' => $method->byRef, 'params' => $params, 'return' => $return === null ? null : $this->readType($return), 'tentative' => false];
    }

    /** @return array{required: int, byRef: bool, params: list<array<string, mixed>>, return: ?array<string, mixed>, tentative: bool} */
    private function readHost(\ReflectionMethod $method): array
    {
        $params = [];
        foreach ($method->getParameters() as $param) {
            $default = null;
            if ($param->isOptional() && !$param->isVariadic()) {
                $default = '<default>';
                if ($param->isDefaultValueAvailable()) {
                    $value = preg_match('/<optional> .*?\$\w+ = (.*) \]$/s', (string) $param, $match) === 1 ? $match[1] : '<default>';
                    $default = $value === 'NULL' ? 'null' : $value;
                }
            }
            $params[] = ['name' => $param->getName(), 'type' => $param->getType() === null ? null : $this->readHostType($param->getType()), 'byRef' => $param->isPassedByReference(), 'variadic' => $param->isVariadic(), 'default' => $default];
        }
        $type = $method->getReturnType() ?? $method->getTentativeReturnType();
        return ['required' => $method->getNumberOfRequiredParameters(), 'byRef' => $method->returnsReference(), 'params' => $params, 'return' => $type === null ? null : $this->readHostType($type), 'tentative' => $method->getReturnType() === null];
    }

    /** @return array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} */
    private function readHostType(\ReflectionType $type): array
    {
        $read = ['mask' => $type->allowsNull() ? self::NULL : 0, 'names' => [], 'sets' => [], 'isSet' => $type instanceof \ReflectionIntersectionType];
        if ($type instanceof \ReflectionIntersectionType) {
            $read['sets'][] = array_map(strval(...), $type->getTypes());
            return $read;
        }
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if ($one instanceof \ReflectionIntersectionType) {
                $read['sets'][] = array_map(strval(...), $one->getTypes());
            } elseif ($one instanceof \ReflectionNamedType && ($one->isBuiltin() || $one->getName() === 'static')) {
                $read['mask'] |= self::MASKS[$one->getName()] ?? 0;
                if ($one->getName() === 'iterable') {
                    $read['names'][] = 'Traversable';
                }
            } elseif ($one instanceof \ReflectionNamedType) {
                $read['names'][] = $one->getName();
            }
        }
        return $read;
    }

    /** @return array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} what a type allows: kinds of values, classes, and classes that a value must have all of */
    private function readType(Node $type): array
    {
        $known = $type->getAttribute('linked');
        if ($known !== null) {
            return $known;
        }
        $read = ['mask' => 0, 'names' => [], 'sets' => [], 'isSet' => $type instanceof Node\IntersectionType];
        $add = static function (Node $part) use (&$add, &$read): void {
            if ($part instanceof Node\NullableType) {
                $read['mask'] |= self::NULL;
                $add($part->type);
            } elseif ($part instanceof Node\UnionType) {
                array_map($add, $part->types);
            } elseif ($part instanceof Node\IntersectionType) {
                $read['sets'][] = array_map(static fn (Node $one) => $one instanceof Node\Name || $one instanceof Node\Identifier ? $one->toString() : '', $part->types);
            } elseif ($part instanceof Node\Identifier && isset(self::MASKS[$part->toLowerString()])) {
                $read['mask'] |= self::MASKS[$part->toLowerString()];
                if ($part->toLowerString() === 'iterable') {
                    $read['names'][] = 'Traversable';
                }
            } elseif ($part instanceof Node\Name || $part instanceof Node\Identifier) {
                if ($part->toLowerString() === 'static') {
                    $read['mask'] |= self::STATIC;
                } else {
                    $read['names'][] = $part->toString();
                }
            }
        };
        $add($type);
        $type->setAttribute('linked', $read);
        return $read;
    }

    /** @param array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} $type */
    private function showType(array $type, ClassDef $scope): string
    {
        $parts = array_map(static fn (array $set) => $type['isSet'] && ($type['mask'] & self::NULL) === 0 ? implode('&', $set) : '(' . implode('&', $set) . ')', $type['sets']);
        foreach ($type['names'] as $name) {
            $parts[] = $this->resolveName($name, $scope);
        }
        if ($type['mask'] === self::MIXED) {
            return implode('|', [...$parts, 'mixed']);
        }
        foreach (self::NAMES as $name => $mask) {
            if (($type['mask'] & $mask) === $mask && !(($mask === 2 || $mask === 4) && ($type['mask'] & self::BOOL) === self::BOOL)) {
                $parts[] = $name;
            }
        }
        $text = implode('|', $parts);
        return ($type['mask'] & self::NULL) === 0 ? $text : ($text !== '' && strpbrk($text, '|&') === false ? "?{$text}" : ($text === '' ? 'null' : "{$text}|null"));
    }

    private function showMethod(FunctionDef $method, ClassDef $scope, ?ClassDef $parent = null): string
    {
        $signature = $this->readSignature($method);
        $params = [];
        foreach ($signature['params'] as $index => $param) {
            $params[] = ($param['type'] === null ? '' : $this->showType($param['type'], $scope) . ' ') . ($param['byRef'] ? '&' : '') . ($param['variadic'] ? '...' : '') . "\${$param['name']}"
                . ($index < $signature['required'] || $param['variadic'] ? '' : ' = ' . (is_string($param['default']) ? $param['default'] : ($param['default'] === null ? '' : self::showDefault($param['default'], $scope))));
        }
        $of = $method->class ?? $scope;
        $of = $parent === null ? $of : $this->findSource($method, $of, $parent);
        return ($signature['byRef'] ? '& ' : '') . Program::shorten($of->name) . "::{$method->name}(" . implode(', ', $params) . ')' . ($signature['return'] === null ? '' : ': ' . $this->showType($signature['return'], $scope));
    }

    private static function showDefault(Expr $value, ClassDef $scope): string
    {
        return match (true) {
            $value instanceof Node\Scalar\String_ => "'" . substr($value->value, 0, 10) . (strlen($value->value) > 10 ? '...' : '') . "'",
            $value instanceof Node\Scalar\Int_, $value instanceof Node\Scalar\Float_ => (string) $value->value,
            $value instanceof Expr\UnaryMinus && ($value->expr instanceof Node\Scalar\Int_ || $value->expr instanceof Node\Scalar\Float_) => (string) -$value->expr->value,
            $value instanceof Expr\Array_ => $value->items === [] ? '[]' : '[...]',
            $value instanceof Expr\ConstFetch => in_array($value->name->toLowerString(), ['true', 'false', 'null'], true) ? $value->name->toLowerString() : $value->name->toString(),
            $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class' && $value->class->toLowerString() !== 'static' && !$scope->node instanceof Stmt\Trait_ => "'" . ($value->class->toLowerString() === 'self' ? $scope->name : $value->class->toString()) . "'",
            $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier => "{$value->class->toString()}::{$value->name->toString()}",
            default => self::compute($value, $scope),
        };
    }

    /** What PHP has already computed when it compiles a default. */
    private static function compute(Expr $value, ClassDef $scope): string
    {
        try {
            $computed = (new ConstExprEvaluator())->evaluateDirectly($value);
        } catch (ConstExprEvaluationException | \Error) {
            return '<expression>';
        }
        return self::showDefault(\PhpParser\BuilderHelpers::normalizeValue($computed), $scope);
    }

    // Types

    private function resolveName(string $name, ClassDef $scope): string
    {
        return match (strtolower($name)) {
            'self' => $scope->name,
            'parent' => $scope->parent->name ?? ($scope->node instanceof Stmt\Class_ && $scope->node->extends !== null ? $scope->node->extends->toString() : $name),
            default => $name,
        };
    }

    /** Whether there is such a class, although it may not be finished. */
    private function exists(string $name, ClassDef $scope): bool
    {
        $key = strtolower($name);
        if ($key === strtolower($scope->name)) {
            return true;
        }
        if (isset($this->pending[$key])) {
            $this->used[$key] = true;
            return true;
        }
        return $this->program->find($name) !== null || Program::isOfPhp($name);
    }

    private function isSubclass(string $name, string $of): bool
    {
        $key = strtolower($name);
        if ($key === strtolower($of)) {
            return true;
        }
        $class = $this->pending[$key]['class'] ?? $this->program->find($name);
        if ($class !== null) {
            return $class->isA($of) || ($found = $this->program->find($of)) !== null && $class->isA($found->name);
        }
        if (!isset($this->pending[$key])) {
            return is_a($name, $of, true);
        }
        $node = $this->pending[$key]['node'];
        $above = $node instanceof Stmt\Class_ ? [...($node->extends === null ? [] : [$node->extends]), ...$node->implements] : ($node instanceof Stmt\Interface_ ? $node->extends : ($node instanceof Stmt\Enum_ ? $node->implements : []));
        foreach ($above as $one) {
            if ($one->toLowerString() !== $key && $this->isSubclass($one->toString(), $of)) {
                return true;
            }
        }
        return false;
    }

    private function isSubtype(Node $type, ClassDef $scope, Node $of, ClassDef $ofScope): int
    {
        return $this->isCovariant($this->readType($type), $scope, $this->readType($of), $ofScope);
    }

    /** @param int $variance 0 for the same type, 1 for one that may be narrower, -1 for one that may be wider */
    private function checkTypes(Node $type, ClassDef $scope, Node $of, ClassDef $ofScope, int $variance): int
    {
        return max($variance === -1 ? self::SUCCESS : $this->isSubtype($type, $scope, $of, $ofScope), $variance === 1 ? self::SUCCESS : $this->isSubtype($of, $ofScope, $type, $scope));
    }

    /**
     * Whether all values of a type are of another one.
     *
     * @param array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} $type
     * @param array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} $of
     */
    private function isCovariant(array $type, ClassDef $scope, array $of, ClassDef $ofScope): int
    {
        if ($of['mask'] === self::MIXED && ($type['mask'] & self::MASKS['void']) === 0) {
            return self::SUCCESS;
        }
        $added = $type['mask'] & ~$of['mask'];
        if (($added & self::STATIC) !== 0 && $this->allowsSelf($of, $ofScope, $scope)) {
            $added &= ~self::STATIC;
        }
        if ($added === self::NEVER) {
            return self::SUCCESS;
        }
        if ($added !== 0) {
            return self::ERROR;
        }
        $isUnresolved = false;
        foreach ([...$type['sets'], ...$type['names']] as $part) {
            $found = is_array($part) ? $this->isSetOf($part, $scope, $of, $ofScope) : $this->isClassOf($this->resolveName($part, $scope), $scope, $of, $ofScope);
            if ($found === self::ERROR) {
                return self::ERROR;
            }
            $isUnresolved = $isUnresolved || $found === self::UNRESOLVED;
        }
        if (!$isUnresolved) {
            return self::SUCCESS;
        }
        foreach ([[$type, $scope], [$of, $ofScope]] as [$one, $in]) {
            foreach ([...array_merge(...$one['sets']), ...$one['names']] as $name) {
                $name = $this->resolveName($name, $in);
                if (!$this->exists($name, $in)) {
                    $this->delayed[strtolower($name)] ??= $name;
                }
            }
        }
        return self::UNRESOLVED;
    }

    /** @param array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} $type */
    private function allowsSelf(array $type, ClassDef $scope, ClassDef $self): bool
    {
        if (($type['mask'] & self::OBJECT) !== 0) {
            return true;
        }
        foreach ([...$type['names'], ...array_merge(...$type['sets'])] as $name) {
            $name = $this->resolveName($name, $scope);
            if ($this->exists($name, $self) && $this->isSubclass($self->name, $name)) {
                return true;
            }
        }
        return false;
    }

    /** @param array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} $of */
    private function isClassOf(string $name, ClassDef $scope, array $of, ClassDef $ofScope): int
    {
        $isUnresolved = false;
        $isFinal = $scope->node instanceof Stmt\Class_ && $scope->node->isFinal();
        if (($of['mask'] & self::OBJECT) !== 0) {
            if ($this->exists($name, $scope)) {
                return self::SUCCESS;
            }
            $isUnresolved = true;
        }
        if (($of['mask'] & self::CALLABLE) !== 0) {
            if (strcasecmp($name, 'Closure') === 0) {
                return self::SUCCESS;
            }
            $isUnresolved = $isUnresolved || !$this->exists($name, $scope);
        }
        if (PHP_VERSION_ID >= 80500 && ($of['mask'] & self::STATIC) !== 0 && ($isFinal || $scope->isEnum())) {
            if (strcasecmp($name, $scope->name) === 0) {
                return self::SUCCESS;
            }
            $isUnresolved = $isUnresolved || !$this->exists($name, $scope);
        }
        foreach ($of['sets'] as $set) {
            $found = self::SUCCESS;
            foreach ($set as $one) {
                $found = max($found, $this->isOne($name, $scope, $this->resolveName($one, $ofScope), $ofScope));
            }
            if ($found === self::SUCCESS) {
                return self::SUCCESS;
            }
            $isUnresolved = $isUnresolved || $found === self::UNRESOLVED;
        }
        foreach ($of['names'] as $one) {
            $found = $this->isOne($name, $scope, $this->resolveName($one, $ofScope), $ofScope);
            if ($found === self::SUCCESS) {
                return self::SUCCESS;
            }
            $isUnresolved = $isUnresolved || $found === self::UNRESOLVED;
        }
        return $isUnresolved ? self::UNRESOLVED : self::ERROR;
    }

    private function isOne(string $name, ClassDef $scope, string $of, ClassDef $ofScope): int
    {
        if (strcasecmp($name, $of) === 0) {
            return self::SUCCESS;
        }
        $isThere = $this->exists($name, $scope);
        if (!$this->exists($of, $ofScope) || !$isThere) {
            return self::UNRESOLVED;
        }
        return $this->isSubclass($name, $of) ? self::SUCCESS : self::ERROR;
    }

    /**
     * @param list<string> $set classes that a value has all of
     * @param array{mask: int, names: list<string>, sets: list<list<string>>, isSet: bool} $of
     */
    private function isSetOf(array $set, ClassDef $scope, array $of, ClassDef $ofScope): int
    {
        $isUnresolved = false;
        if (($of['mask'] & self::OBJECT) !== 0) {
            foreach ($set as $name) {
                if ($this->exists($this->resolveName($name, $scope), $scope)) {
                    return self::SUCCESS;
                }
                $isUnresolved = true;
            }
        }
        foreach ([...$of['sets'], ...array_map(static fn (string $name) => [$name], $of['names'])] as $other) {
            $all = self::SUCCESS;
            foreach ($other as $one) {
                $best = self::ERROR;
                foreach ($set as $name) {
                    $best = min($best, $this->isOne($this->resolveName($name, $scope), $scope, $this->resolveName($one, $ofScope), $ofScope));
                }
                $all = max($all, $best);
                if ($best === self::ERROR) {
                    break;
                }
            }
            if ($all === self::SUCCESS) {
                return self::SUCCESS;
            }
            $isUnresolved = $isUnresolved || $all === self::UNRESOLVED;
        }
        return $isUnresolved ? self::UNRESOLVED : self::ERROR;
    }

    // Constants and properties

    /**
     * @param array{Expr, ClassDef, Stmt\ClassConst} $own
     * @param array{Expr, ClassDef, Stmt\ClassConst} $parent
     */
    private function checkConstant(ClassDef $class, string $name, array $own, array $parent): void
    {
        [, $owner, $node] = $own;
        [, $of, $other] = $parent;
        if ($of !== $owner && ($other->flags & Modifiers::FINAL) !== 0) {
            $this->fail("{$owner->name}::{$name} cannot override final constant {$of->name}::{$name}");
        }
        if ($owner !== $of && $owner !== $class) {
            $this->fail("{$this->kindOf($class)} {$class->name} inherits both {$owner->name}::{$name} and {$of->name}::{$name}, which is ambiguous");
        }
        $level = static fn (int $flags) => ($flags & Modifiers::PRIVATE) !== 0 ? 2 : (($flags & Modifiers::PROTECTED) !== 0 ? 1 : 0);
        if ($level($node->flags) > $level($other->flags)) {
            $this->fail("Access level to {$class->name}::{$name} must be " . ['public', 'protected', 'private'][$level($other->flags)] . ' (as in ' . strtolower($this->kindOf($of)) . " {$of->name})" . ($level($other->flags) === 0 ? '' : ' or weaker'));
        }
        if ($level($other->flags) !== 2 && $other->type !== null) {
            $test = fn () => $node->type === null ? self::ERROR : $this->isSubtype($node->type, $owner, $other->type, $of);
            $report = fn () => $this->fail("Type of {$owner->name}::{$name} must be compatible with {$of->name}::{$name} of type " . $this->showType($this->readType($other->type), $of));
            $found = $test();
            if ($found === self::ERROR) {
                $report();
            }
            if ($found === self::UNRESOLVED) {
                $this->obligations[strtolower($class->name)][] = static fn () => $test() === self::SUCCESS ? null : $report();
            }
        }
    }

    private function getVariance(PropertyDef $property): int
    {
        return $property->hooks === [] || $property->isBacked ? 0 : (!isset($property->hooks['set']) ? 1 : (!isset($property->hooks['get']) ? -1 : 0));
    }

    /** Whether a property can be read, or written, without a hook or with one. */
    private static function hasOperation(PropertyDef $property, string $hook): bool
    {
        return ($property->isBacked && !($property->hooks !== [] && ($property->flags & Modifiers::ABSTRACT) !== 0) && ($hook === 'get' || !$property->isReadonly)) || isset($property->hooks[$hook]);
    }

    private function inheritProperty(ClassDef $class, string $name, PropertyDef $parent): void
    {
        $own = $class->properties[$name] ?? null;
        if ($own === null || $own->class !== $class) {
            return;
        }
        $of = $parent->class;
        if (($parent->flags & Modifiers::FINAL) !== 0) {
            $this->fail("Cannot override final property {$of->name}::\${$name}");
        }
        if ($parent->visibility === 'private') {
            return;
        }
        if ($parent->isStatic !== $own->isStatic) {
            $this->fail('Cannot redeclare ' . ($parent->isStatic ? 'static ' : 'non static ') . "{$of->name}::\${$name} as " . ($own->isStatic ? 'static ' : 'non static ') . "{$class->name}::\${$name}");
        }
        $isAbstract = $this->isAbstractProperty($parent);
        if ($parent->isReadonly !== $own->isReadonly && !$isAbstract) {
            $this->fail('Cannot redeclare ' . ($parent->isReadonly ? 'readonly' : 'non-readonly') . " property {$of->name}::\${$name} as " . ($own->isReadonly ? 'readonly' : 'non-readonly') . " {$class->name}::\${$name}");
        }
        $levels = ['public' => 0, 'protected' => 1, 'private' => 2];
        $isGetOnly = $parent->hooks !== [] && !isset($parent->hooks['set']) && ($isAbstract || !$parent->isBacked);
        if ($own->writeVisibility !== $own->visibility && !$isGetOnly && $levels[$own->writeVisibility] > $levels[$parent->writeVisibility]) {
            $hasOwn = $parent->writeVisibility !== $parent->visibility;
            $this->fail("Set access level of {$class->name}::\${$name} must be " . ($hasOwn ? "{$parent->writeVisibility}(set)" : 'omitted') . " (as in class {$of->name})" . ($hasOwn ? ' or weaker' : ''));
        }
        if ($own->isReadonly && $own->visibility === 'public' && $own->writeVisibility === 'public' && $isAbstract && isset($parent->hooks['set']) && PHP_VERSION_ID >= 80400) {
            $this->fail("Set access level of {$class->name}::\${$name} must be omitted (as in class {$of->name})"); // what is readonly is protected(set)
        }
        if ($levels[$own->visibility] > $levels[$parent->visibility]) {
            $this->fail("Access level to {$class->name}::\${$name} must be {$parent->visibility} (as in class {$of->name})" . ($parent->visibility === 'public' ? '' : ' or weaker'));
        }
        foreach (['get', 'set'] as $hook) {
            $child = $own->hooks[$hook] ?? null;
            $above = $parent->hooks[$hook] ?? null;
            if ($child !== null && $child->class === $class && self::hasOperation($parent, $hook)) {
                $this->overridden["{$name}::{$hook}"] = true;
            }
            if ($above === null || $child === null || $child === $above) {
                continue;
            }
            if ($this->isFinal($above)) {
                $this->fail("Cannot override final property hook {$of->name}::{$above->name}()");
            }
            $isNarrower = $hook === 'set' && isset($above->params[0]->type, $child->params[0]->type) && $this->isSubtype($above->params[0]->type, $of, $child->params[0]->type, $class) === self::ERROR;
            if (($above->byRef && !$child->byRef) || $isNarrower) {
                $this->fail("Declaration of {$this->showHook($child, $class)} must be compatible with {$this->showHook($above, $of)}", $child);
            }
        }
        if ($parent->type !== null) {
            $variance = $this->getVariance($isAbstract ? new PropertyDef($parent->name, $parent->type, null, 'public', 'public', false, false, $of, [], 0, $parent->hooks, null, false) : $parent);
            $test = fn () => $own->type === null ? self::ERROR : $this->checkTypes($own->type, $class, $parent->type, $of, $variance);
            $report = fn () => $this->fail("Type of {$class->name}::\${$name} must be " . [0 => '', 1 => 'subtype of ', -1 => 'supertype of '][$variance] . $this->showType($this->readType($parent->type), $of) . " (as in class {$of->name})");
            $found = $test();
            if ($found === self::ERROR) {
                $report();
            }
            if ($found === self::UNRESOLVED) {
                $this->obligations[strtolower($class->name)][] = static fn () => $test() === self::SUCCESS ? null : $report();
            }
            $setter = $parent->hooks['set'] ?? null;
            if ($isAbstract && $setter !== null && !isset($own->hooks['set']) && $own->type !== null && ($setter->params[0]->type ?? null) !== null && $this->isSubtype($setter->params[0]->type, $of, $own->type, $class) === self::ERROR) {
                $this->fail("Set type of {$class->name}::\${$name} must be supertype of " . $this->showType($this->readType($setter->params[0]->type), $of) . ' (as in ' . strtolower($this->kindOf($of)) . " {$of->name})");
            }
        } elseif ($own->type !== null) {
            $this->fail("Type of {$class->name}::\${$name} must be omitted to match the parent definition in class {$of->name}");
        }
        $this->overridden[$name] = true;
    }

    private function showHook(FunctionDef $hook, ClassDef $of): string
    {
        return $this->showMethod($hook, $of) . (str_ends_with($hook->name, '::set') && $hook->returnType === null ? ': void' : '');
    }

    private function isAbstractProperty(PropertyDef $property): bool
    {
        return ($property->flags & Modifiers::ABSTRACT) !== 0 || ($property->class->node instanceof Stmt\Interface_ && $property->hooks !== []);
    }

    /** What only shows once it is known what a property with hooks inherits. */
    private function checkHooked(ClassDef $class): void
    {
        foreach ($class->properties as $name => $property) {
            if ($property->class !== $class || $property->hooks === []) {
                continue;
            }
            if (($property->hooks['get'] ?? null)?->byRef === true && $property->isBacked && isset($property->hooks['set']) && !$this->isAbstractProperty($property)) {
                $this->fail("Get hook of backed property {$class->name}::{$name} with set hook may not return by reference");
            }
        }
    }

    private function checkSetTypes(ClassDef $class): void
    {
        foreach ($class->properties as $name => $property) {
            $param = $property->class === $class && isset($property->hooks['set']) ? $property->hooks['set']->params[0] ?? null : null;
            if ($param?->type === null || $param->type === $property->type) {
                continue;
            }
            $test = fn () => $property->type === null ? self::ERROR : $this->isSubtype($property->type, $class, $param->type, $class);
            $report = fn () => $this->fail('Type of parameter $' . ($param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '') . " of hook {$class->name}::\${$name}::set must be compatible with property type");
            $found = $test();
            if ($found === self::ERROR) {
                $report();
            }
            if ($found === self::UNRESOLVED) {
                $this->obligations[strtolower($class->name)][] = static fn () => $test() === self::SUCCESS ? null : $report();
            }
        }
    }

    // Interfaces

    /**
     * @param list<ClassDef> $interfaces
     * @param array<string, array<string, mixed>> $methods
     * @param array<string, array{Expr, ClassDef, Stmt\ClassConst}> $constants
     */
    private function implement(ClassDef $class, ?ClassDef $parent, array $interfaces, array &$methods, array &$constants): void
    {
        $inherited = $parent === null ? [] : $this->listInterfaces($parent);
        $new = [];
        foreach ($interfaces as $interface) {
            $key = strtolower($interface->name);
            if (isset($this->obligations[$key])) {
                $this->obligations[strtolower($class->name)][] = fn () => $this->resolve($key);
            }
            if (isset($new[$key])) {
                $this->fail("{$this->kindOf($class)} {$class->name} cannot implement previously implemented interface {$interface->name}");
            }
            if (isset($inherited[$key])) {
                foreach ($interface->constants as $name => $constant) {
                    isset($constants[$name]) && $constants[$name][1] !== $constant[1] && $this->checkConstant($class, $name, $constants[$name], $constant);
                }
                continue;
            }
            $new[$key] = $interface;
        }
        if ($class->isEnum()) {
            $new['unitenum'] = $this->program->find('UnitEnum');
            if ($class->node->scalarType !== null) {
                $new['backedenum'] = $this->program->find('BackedEnum');
            }
        }
        foreach ($inherited as $interface) {
            $this->allow($class, $interface, $methods);
        }
        $done = $inherited;
        foreach ($new as $key => $interface) {
            if ($interface === null) {
                continue;
            }
            foreach ($interface->constants as $name => $constant) {
                if (isset($constants[$name])) {
                    $constants[$name][1] === $constant[1] || $this->checkConstant($class, $name, $constants[$name], $constant);
                } else {
                    $constants[$name] = $constant;
                }
            }
            if (array_intersect_key($class->cases, $interface->constants) !== []) {
                $name = (string) array_key_first(array_intersect_key($class->cases, $interface->constants));
                if (($interface->constants[$name][2]->flags & Modifiers::FINAL) !== 0) {
                    $this->fail("{$class->name}::{$name} cannot override final constant {$interface->constants[$name][1]->name}::{$name}");
                }
            }
            foreach ($class->isEnum() && in_array($key, ['unitenum', 'backedenum'], true) ? [] : $interface->methods as $name => $method) {
                if (!isset($methods[$name])) {
                    $methods[$name] = self::entry($method, $method->class ?? $interface, false);
                } elseif ($methods[$name]['method'] !== $method) {
                    $this->inheritMethod($class, $methods[$name], $method, $interface);
                }
            }
            foreach ($interface->properties as $name => $property) {
                $this->inheritProperty($class, $name, $property);
            }
            foreach ([$key => $interface] + $this->listInterfaces($interface) as $other => $one) {
                if (!isset($done[$other])) {
                    $done[$other] = $one;
                    $this->allow($class, $one, $methods);
                }
            }
        }
    }

    /**
     * Whether a class may have an interface of PHP.
     *
     * @param array<string, array<string, mixed>> $methods
     */
    private function allow(ClassDef $class, ClassDef $interface, array $methods): void
    {
        if ($class->node instanceof Stmt\Interface_ || !$interface->isStub) {
            return;
        }
        $isAbstract = $class->node instanceof Stmt\Class_ && $class->node->isAbstract();
        switch (strtolower($interface->name)) {
            case 'traversable':
                if (!$isAbstract && !$class->isA('Iterator') && !$class->isA('IteratorAggregate')) {
                    $this->fail("{$this->kindOf($class)} {$class->name} must implement interface Traversable as part of either Iterator or IteratorAggregate", null, E_CORE_ERROR);
                }
                break;
            case 'iterator':
            case 'iteratoraggregate':
                if ($class->isA('Iterator') && $class->isA('IteratorAggregate')) {
                    $this->fail("Class {$class->name} cannot implement both Iterator and IteratorAggregate at the same time");
                }
                break;
            case 'serializable':
                if (!$isAbstract && (!isset($methods['__serialize']) || !isset($methods['__unserialize'])) && !$class->isEnum()) {
                    $this->notes[] = [E_DEPRECATED, "{$class->name} implements the Serializable interface, which is deprecated. Implement __serialize() and __unserialize() instead (or in addition, if support for old PHP versions is necessary)", $class->file, self::lineOf($class->node)];
                }
                break;
            case 'datetimeinterface':
                if (!$class->isA('DateTime') && !$class->isA('DateTimeImmutable')) {
                    $this->fail("DateTimeInterface can't be implemented by user classes");
                }
                break;
            case 'throwable':
                if (!$class->isA('Exception') && !$class->isA('Error')) {
                    $this->fail("{$this->kindOf($class)} {$class->name} cannot implement interface Throwable" . ($class->isEnum() ? '' : ', extend Exception or Error instead'));
                }
                break;
            case 'unitenum':
            case 'backedenum':
                if (!$class->isEnum()) {
                    $this->fail("Non-enum class {$class->name} cannot implement interface {$interface->name}");
                }
                if (strtolower($interface->name) === 'backedenum' && $class->node->scalarType === null) {
                    $this->fail("Non-backed enum {$class->name} cannot implement interface {$interface->name}");
                }
                break;
        }
    }

    /** @param array<string, array<string, mixed>> $methods */
    private function checkAbstract(ClassDef $class, array $methods): void
    {
        $isAbstract = $class->node instanceof Stmt\Class_ && $class->node->isAbstract();
        $missing = [];
        foreach ($methods as $key => $entry) {
            if ($this->isAbstract($entry['method']) && (!$isAbstract || $entry['visibility'] === 'private') && !($class->isEnum() && in_array($key, ['cases', 'from', 'tryfrom'], true) && $entry['scope']->isStub)) {
                $missing[] = $entry['scope']->name . "::{$entry['name']}";
            }
        }
        if (!$isAbstract) {
            $properties = $class->properties;
            foreach ($this->listInterfaces($class) as $interface) {
                foreach ($interface->properties as $name => $property) {
                    $properties[$name] ??= $property;
                    foreach ($property->class !== $class && $properties[$name] !== $property ? $property->hooks : [] as $hook => $function) {
                        if ($this->isAbstract($function) && !self::hasOperation($properties[$name], $hook)) {
                            $missing["{$name}::{$hook}"] = $property->class->name . "::\${$name}::{$hook}";
                        }
                    }
                }
            }
            foreach ($properties as $name => $property) {
                foreach ($property->hooks as $hook => $function) {
                    if ($this->isAbstract($function)) {
                        $missing["{$name}::{$hook}"] = $property->class->name . "::\${$name}::{$hook}";
                    }
                }
                for ($parent = $class->parent; $property->class === $class && $parent !== null; $parent = $parent->parent) {
                    foreach (($parent->properties[$name] ?? null)?->hooks ?? [] as $hook => $function) {
                        if ($this->isAbstract($function) && !self::hasOperation($property, $hook)) {
                            $missing["{$name}::{$hook}"] = ($function->class ?? $parent)->name . "::\${$name}::{$hook}";
                        }
                    }
                }
            }
        }
        if ($missing === []) {
            return;
        }
        $missing = array_values($missing);
        $count = count($missing);
        $plural = $count > 1 ? 's' : '';
        $list = implode(', ', array_slice($missing, 0, 3)) . ($count > 3 ? ', ...' : '');
        $what = "{$this->kindOf($class)} {$class->name}";
        $this->fail(!$isAbstract && !$class->isEnum() && (PHP_VERSION_ID < 80500 || $class->node->name !== null)
            ? "{$what} contains {$count} abstract method{$plural} and must therefore be declared abstract or implement the remaining method" . (PHP_VERSION_ID < 80500 ? 's' : $plural) . " ({$list})"
            : "{$what} must implement {$count} abstract method{$plural} ({$list})", level: E_ERROR);
    }

    /** @param array<string, array<string, mixed>> $methods */
    private function checkEnum(ClassDef $class, array $methods): void
    {
        foreach ($class->node->getMethods() as $method) {
            if ($class->hasEnumMethod($method->name->toString())) {
                $this->fail("Cannot redeclare {$class->name}::{$method->name->toLowerString()}()");
            }
        }
        foreach ($class->node instanceof Stmt\Enum_ ? $class->node->implements : [] as $interface) {
            // An enum has these without a word of its own.
            if (in_array($interface->toLowerString(), ['unitenum', 'backedenum'], true)) {
                $this->fail("Enum {$class->name} cannot implement previously implemented interface " . ($interface->toLowerString() === 'unitenum' ? 'UnitEnum' : 'BackedEnum'));
            }
        }
        if ($class->isA('Serializable')) {
            $this->interpreter->say(E_DEPRECATED, "{$class->name} implements the Serializable interface, which is deprecated. Implement __serialize() and __unserialize() instead (or in addition, if support for old PHP versions is necessary)", $class->file, self::lineOf($class->node));
        }
        foreach ($class->properties as $name => $property) {
            if (!$property->class->isStub) {
                $this->fail("Enum {$class->name} cannot include properties");
            }
        }
        foreach (['__construct', '__destruct', '__clone', '__get', '__set', '__unset', '__isset', '__toString', '__debugInfo', '__serialize', '__unserialize', '__sleep', '__wakeup', '__set_state'] as $name) {
            if (isset($methods[strtolower($name)])) {
                $this->fail("Enum {$class->name} cannot include magic method {$name}");
            }
        }
        if ($class->isA('Serializable')) {
            $this->fail("Enum {$class->name} cannot implement the Serializable interface");
        }
    }

    // At the end

    private function checkOverride(ClassDef $class): void
    {
        [$methods, $this->overriding, $done, $this->overridden] = [$this->overriding, [], $this->overridden, []];
        if ($class->node instanceof Stmt\Trait_) {
            return;
        }
        foreach ($methods as $entry) {
            if ($entry['override']) {
                $this->fail("{$entry['scope']->name}::{$entry['name']}() has #[\\Override] attribute, but no matching parent method exists", $entry['method']);
            }
        }
        foreach ($class->properties as $name => $property) {
            if ($property->class !== $class) {
                continue;
            }
            if (PHP_VERSION_ID >= 80500 && !isset($done[$name]) && $this->has($property->attributes, 'override')) {
                $this->fail("{$class->name}::\${$name} has #[\\Override] attribute, but no matching parent property exists");
            }
            foreach ($property->hooks as $hook => $function) {
                if ($function->node instanceof Node\PropertyHook && !isset($done["{$name}::{$hook}"]) && $this->has($function->node->attrGroups, 'override')) {
                    $this->fail("{$class->name}::{$function->name}() has #[\\Override] attribute, but no matching parent method exists", $function);
                }
            }
        }
    }

    /** Loads the classes that the checks were waiting for. Each may need others in turn. */
    private function loadDelayed(string $for): void
    {
        [$overriding, $overridden] = [$this->overriding, $this->overridden];
        while ($this->delayed !== []) {
            $key = array_key_first($this->delayed);
            $name = $this->delayed[$key];
            unset($this->delayed[$key]);
            if (isset($this->pending[$key])) {
                continue;
            }
            try {
                $this->interpreter->findClass($name);
            } catch (Thrown $thrown) {
                $this->interpreter->fail("During inheritance of {$for}, while autoloading {$name}: Uncaught " . $this->interpreter->callMethod($thrown->object, '__toString'), (string) $thrown->object->props['file'], (int) $thrown->object->props['line']);
            }
        }
        [$this->overriding, $this->overridden] = [$overriding, $overridden];
    }

    private function resolve(string $key): void
    {
        $class = $this->pending[$key]['class'] ?? null;
        if (!isset($this->obligations[$key]) || $class === null) {
            return;
        }
        [$saved, $this->class] = [$this->class, $class];
        $obligations = $this->obligations[$key];
        unset($this->obligations[$key]);
        foreach ($obligations as $check) {
            $check();
        }
        $this->checkOverride($class);
        $this->class = $saved;
    }
}
