<?php

declare(strict_types=1);

// Reflection, as the interpreter of `tla php` runs it. What it asks is
// answered by src/Php/Run/Reflector.php. This file is read, never executed.

namespace {

interface Reflector extends Stringable {}
class ReflectionException extends Exception {}
abstract class Reflection
{
    public static function getModifierNames(int $modifiers): array
    {
        return array_values(array_filter([
            ($modifiers & 64) !== 0 ? 'abstract' : null,
            ($modifiers & 32) !== 0 ? 'final' : null,
            ($modifiers & 512) !== 0 && PHP_VERSION_ID >= 80400 ? 'virtual' : null,
            [1 => 'public', 2 => 'protected', 4 => 'private'][$modifiers & 7] ?? null,
            PHP_VERSION_ID >= 80500 ? [2048 => 'protected(set)', 4096 => 'private(set)'][$modifiers & 6144] ?? null : null,
            ($modifiers & 16) !== 0 ? 'static' : null,
            ($modifiers & (128 | 65536)) !== 0 ? 'readonly' : null,
        ]));
    }
}

abstract class ReflectionType implements Stringable
{
    public function __construct(protected array $type_) {}
    public function allowsNull(): bool { return $this->type_['isNullable']; }
    private function __clone(): void {}
    public static function all_(array $types): array
    {
        $all = [];
        foreach ($types as $type) {
            $all[] = self::make_($type);
        }
        return $all;
    }
    public static function make_(?array $type): ?ReflectionType
    {
        return match ($type['kind'] ?? null) {
            null => null,
            'named' => new ReflectionNamedType($type),
            'union' => new ReflectionUnionType($type),
            'intersection' => new ReflectionIntersectionType($type),
        };
    }
}
class ReflectionNamedType extends ReflectionType
{
    public function getName(): string { return $this->type_['name']; }
    public function isBuiltin(): bool { return $this->type_['isBuiltin']; }
    public function __toString(): string { return ($this->type_['isNullable'] && !in_array($this->type_['name'], ['mixed', 'null'], true) ? '?' : '') . $this->type_['name']; }
}
class ReflectionUnionType extends ReflectionType
{
    public function getTypes(): array { return ReflectionType::all_($this->type_['types']); }
    public function __toString(): string { return implode('|', array_map(fn ($type) => $type instanceof ReflectionIntersectionType ? "({$type})" : (string) $type, $this->getTypes())); }
}
class ReflectionIntersectionType extends ReflectionType
{
    public function getTypes(): array { return ReflectionType::all_($this->type_['types']); }
    public function __toString(): string { return implode('&', array_map(strval(...), $this->getTypes())); }
}

class ReflectionAttribute implements Reflector
{
    const IS_INSTANCEOF = 2;
    public string $name = '';
    private array $target_ = [];
    private int $index_ = 0;
    private bool $isRepeated_ = false;
    private static bool $isMaking_ = false;
    public function __construct() { self::$isMaking_ ? null : throw new ReflectionException('Cannot directly instantiate ReflectionAttribute'); }
    private function __clone(): void {}
    public function getName(): string { return $this->name; }
    public function getArguments(): array { return \TlaPhp\reflect('attribute_arguments', $this->target_, $this->index_); }
    public function newInstance(): object
    {
        if (!class_exists($this->name)) {
            throw new Error("Attribute class \"{$this->name}\" not found");
        }
        return \TlaPhp\reflect('attribute', $this->target_, $this->index_);
    }
    public function isRepeated(): bool { return $this->isRepeated_; }
    public function getTarget(): int { return \TlaPhp\reflect('is_method', $this->target_) ? 4 : ['class' => 1, 'function' => 2, 'closure' => 2, 'method' => 4, 'invoke' => 4, 'hook' => 4, 'property' => 8, 'constant' => 16, 'param' => 32, 'global' => 64][$this->target_[0]]; }
    public function __toString(): string { return \TlaPhp\reflect('attribute_text', $this->target_, $this->index_); }
    /** @param string $of the class that is asked */
    public static function list_(array $target, ?string $name, int $flags, string $of): array
    {
        if (($flags & ~self::IS_INSTANCEOF) !== 0) {
            throw new ValueError("{$of}::getAttributes(): Argument #2 (\$flags) must be a valid attribute filter flag");
        }
        if ($name !== null && ($flags & self::IS_INSTANCEOF) !== 0 && !class_exists($name) && !interface_exists($name, false) && !trait_exists($name, false)) {
            throw new Error("Class \"{$name}\" not found");
        }
        $names = \TlaPhp\reflect('attributes', $target);
        if ($names === []) {
            return [];
        }
        $counts = array_count_values(array_map(strtolower(...), $names));
        $found = [];
        foreach ($names as $index => $class) {
            if ($name === null || (($flags & self::IS_INSTANCEOF) !== 0 ? is_a($class, $name, true) : strcasecmp($class, $name) === 0)) {
                self::$isMaking_ = true;
                $found[] = $one = new ReflectionAttribute();
                self::$isMaking_ = false;
                $one->target_ = $target;
                $one->index_ = $index;
                $one->name = $class;
                $one->isRepeated_ = $counts[strtolower($class)] > 1;
            }
        }
        return $found;
    }
}

/** @since 8.4 */
final class ReflectionConstant implements Reflector
{
    public string $name = '';
    private array $about_ = [];
    public function __construct(string $name)
    {
        $this->about_ = \TlaPhp\reflect('global', $name) ?? throw new ReflectionException("Constant \"{$name}\" does not exist");
        $this->name = $name;
    }
    private function __clone(): void {}
    public function getName(): string { return $this->about_['name']; }
    public function getNamespaceName(): string { return substr($this->about_['name'], 0, (int) strrpos($this->about_['name'], '\\')); }
    public function getShortName(): string { $at = strrpos($this->about_['name'], '\\'); return $at === false ? $this->about_['name'] : substr($this->about_['name'], $at + 1); }
    public function getValue(): mixed { return \TlaPhp\reflect('global_value', $this->about_['name']); }
    public function isDeprecated(): bool { return $this->about_['isDeprecated']; }
    /** @since 8.5 */
    public function getFileName(): string|false { return $this->about_['file']; }
    /** @since 8.5 */
    public function getExtension(): ?object { return $this->about_['extension'] === null ? null : new ReflectionExtension($this->getExtensionName()); }
    /** @since 8.5 */
    public function getExtensionName(): string|false { return $this->about_['extension'] ?? false; }
    /** @since 8.5 */
    public function getAttributes(?string $name = null, int $flags = 0): array { return ReflectionAttribute::list_(['global', $this->about_['name']], $name, $flags, 'ReflectionConstant'); }
    public function __toString(): string { return \TlaPhp\reflect('text', ['global', $this->about_['name']]); }
}

abstract class ReflectionFunctionAbstract implements Reflector
{
    public string $name = '';
    protected array $target_ = [];
    protected array $about_ = [];

    public function getName(): string { return $this->name; }
    public function getShortName(): string { $at = $this->inNamespace() ? strrpos($this->name, '\\') : false; return $at === false ? $this->name : substr($this->name, $at + 1); }
    public function getNamespaceName(): string { return !$this->inNamespace() ? '' : substr($this->name, 0, (int) strrpos($this->name, '\\')); }
    public function inNamespace(): bool { return str_contains($this->name, '\\') && !str_starts_with($this->name, '{closure'); }
    public function getParameters(): array
    {
        $parameters = [];
        foreach ($this->about_['params'] as $index => $_) {
            $parameters[] = new ReflectionParameter($this, $index);
        }
        return $parameters;
    }
    public function getNumberOfParameters(): int { return count($this->about_['params']); }
    public function getNumberOfRequiredParameters(): int { return $this->about_['required']; }
    public function getReturnType(): ?ReflectionType { return ReflectionType::make_($this->about_['returns']); }
    public function hasReturnType(): bool { return $this->about_['returns'] !== null; }
    public function hasTentativeReturnType(): bool { return ($this->about_['tentative'] ?? null) !== null; }
    public function getTentativeReturnType(): ?ReflectionType { return ReflectionType::make_($this->about_['tentative'] ?? null); }
    public function getExtension(): ?object { return $this->getExtensionName() === false ? null : new ReflectionExtension($this->getExtensionName()); }
    public function getExtensionName(): string|false { return $this->about_['extension'] ?? ($this->isInternal() ? \TlaPhp\unsupported('The extension of this function is not modelled') : false); }
    public function getDocComment(): string|false { return $this->about_['doc']; }
    public function getFileName(): string|false { return $this->about_['file']; }
    public function getStartLine(): int|false { return $this->about_['line']; }
    public function getEndLine(): int|false { return $this->about_['end']; }
    public function isGenerator(): bool { return $this->about_['isGenerator']; }
    public function isVariadic(): bool { foreach ($this->about_['params'] as $param) { if ($param['isVariadic']) { return true; } } return false; }
    public function isStatic(): bool { return $this->about_['isStatic']; }
    public function returnsReference(): bool { return $this->about_['byRef']; }
    public function isClosure(): bool { return $this->target_[0] === 'closure'; }
    public function isInternal(): bool { return $this->about_['isInternal']; }
    public function isUserDefined(): bool { return !$this->about_['isInternal']; }
    public function isDeprecated(): bool { return \TlaPhp\reflect('is_deprecated', $this->target_); }
    public function getAttributes(?string $name = null, int $flags = 0): array { return ReflectionAttribute::list_($this->target_, $name, $flags, 'ReflectionFunctionAbstract'); }
    public function getClosureThis(): ?object { return $this->target_[0] === 'closure' ? \TlaPhp\reflect('this', $this->target_[1]) : null; }
    public function getClosureScopeClass(): ?ReflectionClass
    {
        $class = $this->target_[0] === 'closure' ? \TlaPhp\reflect('scope', $this->target_[1]) : null;
        return $class === null ? null : ReflectionClass::of_($class);
    }
    public function getClosureCalledClass(): ?ReflectionClass
    {
        $class = $this->target_[0] === 'closure' ? \TlaPhp\reflect('called', $this->target_[1]) : null;
        return $class === null ? null : ReflectionClass::of_($class);
    }
    public function getClosureUsedVariables(): array { return $this->target_[0] === 'closure' ? \TlaPhp\reflect('used', $this->target_[1]) : []; }
    public function getStaticVariables(): array { return \TlaPhp\reflect('statics', $this->target_); }
    private function __clone(): void {}
    public function target_(): array { return $this->target_; }
    public function about_(): array { return $this->about_; }
}
class ReflectionFunction extends ReflectionFunctionAbstract
{
    public function __construct(Closure|string $function)
    {
        $this->target_ = $function instanceof Closure ? ['closure', $function] : ['function', $function];
        $this->about_ = \TlaPhp\reflect('function', $this->target_) ?? throw new ReflectionException("Function {$function}() does not exist");
        $this->name = $this->about_['name'];
    }
    const IS_DEPRECATED = 2048;
    public function isAnonymous(): bool { return str_starts_with($this->name, '{closure') || str_ends_with($this->name, '\\{closure}'); }
    public function isDisabled(): bool { \TlaPhp\deprecated(PHP_VERSION_ID < 80400 ? 'Method ReflectionFunction::isDisabled() is deprecated' : 'Method ReflectionFunction::isDisabled() is deprecated since 8.0, as ReflectionFunction can no longer be constructed for disabled functions'); return false; }
    public function invoke(mixed ...$args): mixed { return \TlaPhp\reflect('weakly', $this->target_[1], $args); }
    public function invokeArgs(array $args = []): mixed { return \TlaPhp\reflect('weakly', $this->target_[1], $args); }
    public function getClosure(): Closure { return $this->target_[0] === 'closure' ? $this->target_[1] : \TlaPhp\reflect('closure', $this->target_, null); }
    public function __toString(): string { return \TlaPhp\reflect('text', $this->target_); }
}
class ReflectionMethod extends ReflectionFunctionAbstract
{
    const IS_STATIC = 16;
    const IS_PUBLIC = 1;
    const IS_PROTECTED = 2;
    const IS_PRIVATE = 4;
    const IS_ABSTRACT = 64;
    const IS_FINAL = 32;
    public string $class = '';

    public function __construct(object|string $objectOrMethod, ?string $method = null)
    {
        // A trace shows what was given, so that must stay.
        [$of, $name] = [$objectOrMethod, $method];
        if ($name === null) {
            if (PHP_VERSION_ID >= 80400) {
                \TlaPhp\deprecated('Calling ReflectionMethod::__construct() with 1 argument is deprecated, use ReflectionMethod::createFromMethodName() instead');
            }
            if (!is_string($of) || !str_contains($of, '::')) {
                throw new ReflectionException('ReflectionMethod::__construct(): Argument #1 ($objectOrMethod) must be a valid method name');
            }
            [$of, $name] = explode('::', $of, 2);
        }
        if ($of instanceof Closure && strcasecmp($name, '__invoke') === 0) {
            $this->target_ = ['invoke', $of];
            $this->about_ = \TlaPhp\reflect('function', $this->target_);
        } else {
            $class = is_object($of) ? $of::class : ltrim($of, '\\');
            if (!is_object($of) && !class_exists($class) && !interface_exists($class, false) && !trait_exists($class, false) && !enum_exists($class, false)) {
                throw new ReflectionException("Class \"{$class}\" does not exist");
            }
            $this->target_ = ['method', $class, $name];
            $this->about_ = \TlaPhp\reflect('function', $this->target_) ?? throw new ReflectionException('Method ' . \TlaPhp\reflect('name', $class) . "::{$name}() does not exist");
        }
        $this->name = $this->about_['name'];
        $this->class = $this->about_['class'];
    }
    public static function ofInvoke_(?Closure $closure): ReflectionMethod
    {
        $method = \TlaPhp\construct(self::class, null);
        $method->target_ = ['invoke', $closure];
        [$method->about_, $method->name, $method->class] = [\TlaPhp\reflect('function', $method->target_), '__invoke', 'Closure'];
        return $method;
    }
    /** What a parameter of a closure in a class says that it belongs to. */
    public static function ofClosure_(Closure $closure, array $about): ReflectionMethod
    {
        $method = \TlaPhp\construct(self::class, null);
        [$method->target_, $method->about_, $method->name, $method->class] = [['closure', $closure], $about, $about['name'], $about['class']];
        return $method;
    }
    public static function createFromMethodName(string $method): static
    {
        if (!str_contains($method, '::')) {
            throw new ReflectionException('ReflectionMethod::createFromMethodName(): Argument #1 ($method) must be a valid method name');
        }
        return new static(...explode('::', $method, 2));
    }
    public static function ofHook_(string $class, string $property, string $hook): ReflectionMethod
    {
        $method = \TlaPhp\construct(self::class, null);
        $method->target_ = ['hook', $class, $property, $hook];
        $method->about_ = \TlaPhp\reflect('function', $method->target_);
        $method->name = $method->about_['name'];
        $method->class = $method->about_['class'];
        return $method;
    }
    public function isPublic(): bool { return $this->about_['visibility'] === 'public'; }
    public function isProtected(): bool { return $this->about_['visibility'] === 'protected'; }
    public function isPrivate(): bool { return $this->about_['visibility'] === 'private'; }
    public function isAbstract(): bool { return $this->about_['isAbstract']; }
    public function isFinal(): bool { return $this->about_['isFinal']; }
    public function isConstructor(): bool { return strtolower($this->name) === '__construct'; }
    public function isDestructor(): bool { return strtolower($this->name) === '__destruct'; }
    public function getModifiers(): int { return ['public' => 1, 'protected' => 2, 'private' => 4][$this->about_['visibility']] | ($this->isStatic() ? 16 : 0) | ($this->isAbstract() ? 64 : 0) | ($this->isFinal() ? 32 : 0); }
    public function getDeclaringClass(): ReflectionClass { return ReflectionClass::of_($this->class); }
    public function setAccessible(bool $accessible): void { PHP_VERSION_ID >= 80500 && \TlaPhp\is_command_line() && \TlaPhp\deprecated('Method ReflectionMethod::setAccessible() is deprecated since 8.5, as it has no effect since PHP 8.1'); }
    public function invoke(mixed $object = null, mixed ...$args): mixed { return $this->invoke_(__FUNCTION__, $object, $args, func_num_args(), 1); }
    public function invokeArgs(mixed $object = null, array $args = []): mixed { return $this->invoke_(__FUNCTION__, $object, $args, func_num_args(), 2); }
    private function invoke_(string $by, mixed $object, array $args, int $given, int $wanted): mixed
    {
        if ($this->isAbstract()) {
            throw new ReflectionException("Trying to invoke abstract method {$this->class}::{$this->name}()");
        }
        if ($given < $wanted && \TlaPhp\is_command_line()) {
            throw new ArgumentCountError("ReflectionMethod::{$by}() expects " . ($wanted === 1 ? 'at least 1 argument' : 'exactly 2 arguments') . ", {$given} given");
        }
        if ($object !== null && !is_object($object)) {
            throw new TypeError("ReflectionMethod::{$by}(): Argument #1 (\$object) must be of type ?object, " . \TlaPhp\reflect('type_of', $object) . ' given');
        }
        if ($this->target_[0] === 'invoke') {
            return $object(...$args);
        }
        if (!$this->isStatic()) {
            if ($object === null) {
                throw new ReflectionException("Trying to invoke non static method {$this->class}::{$this->name}() without an object");
            }
            if (!$object instanceof $this->class) {
                throw new ReflectionException('Given object is not an instance of the class this method was declared in');
            }
        } elseif ($object !== null && PHP_VERSION_ID >= 80600) {
            \TlaPhp\deprecated("Calling ReflectionMethod::{$by}() for static method {$this->class}::{$this->name}() does not need an object parameter");
        }
        if ($this->target_[0] === 'hook') {
            return \TlaPhp\reflect('call_hook', $this->target_, $object, $args);
        }
        return \TlaPhp\reflect('call', $this->isStatic() ? $this->target_[1] : $this->class, $this->name, $object, $args);
    }
    public function getClosure(?object $object = null): Closure
    {
        if ($this->target_[0] === 'closure' || $this->target_[0] === 'invoke') {
            return $this->target_[1];
        }
        if ($this->isAbstract() && (PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600)) {
            throw new ReflectionException("Trying to create a closure from abstract method {$this->class}::{$this->name}()");
        }
        if (!$this->isStatic()) {
            if ($object === null) {
                throw new ValueError('ReflectionMethod::getClosure(): Argument #1 ($object) cannot be null for non-static methods');
            }
            if (!$object instanceof $this->class) {
                throw new ReflectionException('Given object is not an instance of the class this method was declared in');
            }
        }
        return \TlaPhp\reflect('closure', $this->target_, $this->isStatic() ? null : $object);
    }
    public function hasPrototype(): bool { return $this->findPrototype_() !== null; }
    public function getPrototype(): ReflectionMethod { return new ReflectionMethod($this->findPrototype_() ?? throw new ReflectionException("Method {$this->class}::{$this->name}" . (PHP_VERSION_ID >= 80600 ? '()' : '') . ' does not have a prototype'), $this->name); }
    private function findPrototype_(): ?string { return $this->target_[0] === 'method' ? \TlaPhp\reflect('prototype', $this->class, $this->name) : null; }
    public function __toString(): string { return \TlaPhp\reflect('text', $this->target_); }
}

class ReflectionParameter implements Reflector
{
    public string $name = '';
    private array $target_;
    /** What there is to say of its function. */
    private array $of_;
    private int $index_ = 0;
    private array $about_ = [];

    public function __construct($function, int|string $param)
    {
        if (is_array($function) && !isset($function[0], $function[1])) {
            throw new ReflectionException('Expected array($object, $method) or array($classname, $method)');
        }
        $of = match (true) {
            $function instanceof ReflectionFunctionAbstract => $function,
            is_array($function) => new ReflectionMethod(is_object($function[0]) ? $function[0] : (string) $function[0], (string) $function[1]),
            is_string($function), $function instanceof Closure => new ReflectionFunction($function),
            is_object($function) => new ReflectionMethod($function, '__invoke'),
            default => throw new ReflectionException('ReflectionParameter::__construct(): Argument #1 ($function) must be a string, an array(class, method), or a callable object, ' . get_debug_type($function) . ' given'),
        };
        if (is_int($param) && $param < 0) {
            throw new ValueError('ReflectionParameter::__construct(): Argument #2 ($param) must be greater than or equal to 0');
        }
        [$this->target_, $this->of_] = [$of->target_(), $of->about_()];
        $params = $this->of_['params'];
        $index = is_int($param) ? $param : array_search($param, array_column($params, 'name'), true);
        if ($index === false || !isset($params[$index])) {
            throw new ReflectionException('The parameter specified by its ' . (is_int($param) ? 'offset' : 'name') . ' could not be found');
        }
        $this->index_ = $index;
        $this->about_ = $params[$index];
        $this->name = $this->about_['name'];
    }
    public function getName(): string { return $this->name; }
    public function getPosition(): int { return $this->index_; }
    public function getType(): ?ReflectionType { return ReflectionType::make_($this->about_['type']); }
    public function hasType(): bool { return $this->about_['type'] !== null; }
    public function allowsNull(): bool { return $this->about_['type'] === null || $this->about_['type']['isNullable']; }
    public function isOptional(): bool { return $this->about_['isOptional']; }
    public function isDefaultValueAvailable(): bool { return $this->about_['hasDefault']; }
    public function getDefaultValue(): mixed { return $this->about_['hasDefault'] ? \TlaPhp\reflect('default', $this->target_, $this->index_) : throw new ReflectionException('Internal error: Failed to retrieve the default value'); }
    private function needDefault_(): void { $this->about_['hasDefault'] || \TlaPhp\is_command_line() && throw new ReflectionException('Internal error: Failed to retrieve the default value'); }
    public function isDefaultValueConstant(): bool { $this->needDefault_(); return $this->about_['hasDefault'] && \TlaPhp\reflect('constant_name', $this->target_, $this->index_) !== null; }
    public function getDefaultValueConstantName(): ?string { $this->needDefault_(); return \TlaPhp\reflect('constant_name', $this->target_, $this->index_); }
    public function isVariadic(): bool { return $this->about_['isVariadic']; }
    public function isPassedByReference(): bool { return $this->about_['byRef']; }
    public function canBePassedByValue(): bool { return $this->about_['byValue'] ?? !$this->about_['byRef']; }
    public function isPromoted(): bool { return $this->about_['isPromoted']; }
    public function getDeclaringFunction(): ReflectionFunctionAbstract
    {
        [$kind, $on] = $this->target_;
        return match (true) {
            $kind === 'method' => new ReflectionMethod($on, $this->target_[2]),
            $kind === 'hook' => ReflectionMethod::ofHook_($on, $this->target_[2], $this->target_[3]),
            $kind === 'invoke' => ReflectionMethod::ofInvoke_($on),
            $kind === 'closure' && $this->of_['class'] !== null => ReflectionMethod::ofClosure_($on, $this->of_),
            default => new ReflectionFunction($on),
        };
    }
    public function getDeclaringClass(): ?ReflectionClass { $class = $this->of_['class']; return $class === null ? null : ReflectionClass::of_($class); }
    public function getAttributes(?string $name = null, int $flags = 0): array { return ReflectionAttribute::list_(['param', $this->target_, $this->index_], $name, $flags, 'ReflectionParameter'); }
    public function __toString(): string { return \TlaPhp\reflect('text', ['param', $this->target_, $this->index_]); }
    public function getClass(): ?ReflectionClass
    {
        $this->warnOf_('getClass');
        $type = $this->about_['type'];
        if ($type === null || $type['kind'] !== 'named' || ($type['isBuiltin'] && $type['name'] !== 'iterable')) {
            return null;
        }
        $class = $this->of_['class'];
        $name = strtolower($type['name']);
        if ($name === 'iterable') {
            return new ReflectionClass(Traversable::class);
        }
        if (($name === 'self' || $name === 'parent') && $class === null) {
            throw new ReflectionException("Parameter uses \"{$name}\" as type but function is not a class member");
        }
        if ($name === 'parent') {
            return (new ReflectionClass($class))->getParentClass() ?: throw new ReflectionException('Parameter uses "parent" as type although class does not have a parent');
        }
        return new ReflectionClass($name === 'self' ? $class : ReflectionClass::need_($type['name']));
    }
    public function isArray(): bool { $this->warnOf_('isArray'); return in_array($this->about_['type']['name'] ?? null, ['array'], true); }
    public function isCallable(): bool { $this->warnOf_('isCallable'); return in_array($this->about_['type']['name'] ?? null, ['callable'], true); }
    private function warnOf_(string $method): void { \TlaPhp\deprecated("Method ReflectionParameter::{$method}() is deprecated" . (PHP_VERSION_ID < 80400 ? '' : ' since 8.0, use ReflectionParameter::getType() instead')); }
    private function __clone(): void {}
}

enum PropertyHookType: string { case Get = 'get'; case Set = 'set'; }

class ReflectionProperty implements Reflector
{
    const IS_STATIC = 16;
    const IS_READONLY = 128;
    const IS_PUBLIC = 1;
    const IS_PROTECTED = 2;
    const IS_PRIVATE = 4;
    const IS_ABSTRACT = 64;
    const IS_PROTECTED_SET = 2048;
    const IS_PRIVATE_SET = 4096;
    const IS_VIRTUAL = 512;
    const IS_FINAL = 32;
    public string $name = '';
    public string $class = '';
    private ?array $about_ = null;

    public function __construct(object|string $class, string $property)
    {
        $name = is_object($class) ? $class::class : ReflectionClass::need_($class);
        $this->about_ = \TlaPhp\reflect('property', $name, $property);
        if ($this->about_ === null && !(is_object($class) && array_key_exists($property, get_object_vars($class)))) {
            throw new ReflectionException("Property {$name}::\${$property} does not exist");
        }
        $this->about_ ??= ['class' => $name, 'type' => null, 'visibility' => 'public', 'writeVisibility' => 'public', 'isReadonly' => false, 'isStatic' => false, 'isPromoted' => false, 'hasDefault' => false, 'settable' => null, 'doc' => false, 'hooks' => [], 'isVirtual' => false, 'isDynamic' => true];
        $this->name = $property;
        $this->class = $this->about_['class'];
    }
    public function getName(): string { return $this->name; }
    public function getType(): ?ReflectionType { return ReflectionType::make_($this->about_['type']); }
    public function getSettableType(): ?ReflectionType { return ReflectionType::make_($this->about_['settable']); }
    public function hasType(): bool { return $this->about_['type'] !== null; }
    private function needObject_(?object $object, string $method): void
    {
        if ($object === null) {
            throw new TypeError("ReflectionProperty::{$method}(): Argument #1 (\$object) must be provided for instance properties");
        }
        if (!$object instanceof $this->class && (!$this->isDynamic() || \TlaPhp\is_command_line())) {
            throw new ReflectionException('Given object is not an instance of the class this property was declared in');
        }
    }
    public function getValue(?object $object = null): mixed
    {
        if ($this->isStatic()) {
            return \TlaPhp\reflect('static', $this->class, $this->name);
        }
        $this->needObject_($object, __FUNCTION__);
        return \TlaPhp\reflect('get', $object, $this->name, $this->class);
    }
    public function setValue(mixed $objectOrValue = null, mixed $value = null): void
    {
        $given = func_num_args();
        if ($this->isStatic() && $given > 0) {
            if ($given === 1) {
                \TlaPhp\deprecated('Calling ReflectionProperty::setValue() with a single argument is deprecated');
            } elseif ($objectOrValue !== null && !is_object($objectOrValue) && \TlaPhp\is_command_line()) {
                \TlaPhp\deprecated('Calling ReflectionProperty::setValue() with a 1st argument which is not null or an object is deprecated');
            }
            \TlaPhp\reflect('set_static', $this->class, $this->name, $given === 1 ? $objectOrValue : $value);
            return;
        }
        if ($given < 2) {
            throw new ArgumentCountError("ReflectionProperty::setValue() expects exactly 2 arguments, {$given} given");
        }
        if (!is_object($objectOrValue)) {
            throw new TypeError('ReflectionProperty::setValue(): Argument #1 ($objectOrValue) must be of type object, ' . \TlaPhp\reflect('type_of', $objectOrValue) . ' given');
        }
        if (PHP_VERSION_ID >= 80600 && !$objectOrValue instanceof $this->class && \TlaPhp\is_command_line()) {
            \TlaPhp\deprecated('Calling ReflectionProperty::setValue() with a given object that is not an instance of the class this property was declared in is deprecated');
        }
        \TlaPhp\reflect('set', $objectOrValue, $this->name, $value, $this->class);
    }
    public function getRawValue(object $object): mixed
    {
        $this->needRaw_($object, __FUNCTION__);
        return \TlaPhp\reflect('get_raw', $object, $this->name, $this->class);
    }
    public function setRawValue(object $object, mixed $value): void
    {
        $this->needRaw_($object, __FUNCTION__);
        \TlaPhp\reflect('set_raw', $object, $this->name, $value, $this->class);
    }
    private function needRaw_(object $object, string $method): void
    {
        if ($this->isStatic()) {
            throw new ReflectionException("May not use {$method} on static properties");
        }
        $this->needObject_($object, $method);
        if (\TlaPhp\is_command_line() && \TlaPhp\reflect('kind', $object, $this->name, $this->class)[0] === 'static') {
            throw new ReflectionException("May not use {$method} on static properties");
        }
    }
    public function setRawValueWithoutLazyInitialization(object $object, mixed $value): void { $this->needLazy_($object, __FUNCTION__); \TlaPhp\write_raw($object, $this->name, $value, $this->class); \TlaPhp\is_lazy($object) && \TlaPhp\settle($object, $this->name, true); }
    public function skipLazyInitialization(object $object): void { $this->needLazy_($object, __FUNCTION__); \TlaPhp\is_lazy($object) && \TlaPhp\settle($object, $this->name, false); }
    private function needLazy_(object $object, string $method): void
    {
        [$kind, $class] = \TlaPhp\is_command_line() && $object instanceof $this->class ? \TlaPhp\reflect('kind', $object, $this->name, $this->class) : [$this->isStatic() ? 'static' : ($this->isVirtual() ? 'virtual' : ($this->isDynamic() ? 'dynamic' : null)), $this->class];
        if ($kind !== null) {
            throw new ReflectionException("Can not use {$method} on {$kind} property {$class}::\${$this->name}");
        }
    }
    public function isInitialized(?object $object = null): bool
    {
        if ($this->isStatic()) {
            return \TlaPhp\reflect('is_static_set', $this->class, $this->name);
        }
        $this->needObject_($object, __FUNCTION__);
        return $this->isVirtual() || \TlaPhp\reflect('is_initialized', $object, $this->name, $this->class);
    }
    public function isPublic(): bool { return $this->about_['visibility'] === 'public'; }
    public function isProtected(): bool { return $this->about_['visibility'] === 'protected'; }
    public function isPrivate(): bool { return $this->about_['visibility'] === 'private'; }
    public function isProtectedSet(): bool { return $this->about_['writeVisibility'] === 'protected' && !$this->isProtected(); }
    public function isPrivateSet(): bool { return $this->about_['writeVisibility'] === 'private' && !$this->isPrivate(); }
    public function isReadOnly(): bool { return $this->about_['isReadonly']; }
    public function isStatic(): bool { return $this->about_['isStatic']; }
    public function isLazy(object $object): bool { return \TlaPhp\is_lazy($object = \TlaPhp\instance($object)) && !$this->isStatic() && !$this->isVirtual() && !$this->isDynamic() && !\TlaPhp\is_settled($object, $this->name); }
    public function isPromoted(): bool { return $this->about_['isPromoted']; }
    public function isDefault(): bool { return !isset($this->about_['isDynamic']); }
    public function isDynamic(): bool { return isset($this->about_['isDynamic']); }
    public function isVirtual(): bool { return $this->about_['isVirtual']; }
    public function isAbstract(): bool { return $this->about_['isAbstract'] ?? false; }
    public function isFinal(): bool { return $this->about_['isFinal'] ?? false; }
    public function getMangledName(): string { return $this->isPrivate() ? "\0{$this->class}\0{$this->name}" : ($this->isProtected() ? "\0*\0{$this->name}" : $this->name); }
    private function __clone(): void {}
    public function hasHooks(): bool { return $this->about_['hooks'] !== []; }
    public function getHooks(): array
    {
        $hooks = [];
        foreach (array_intersect(['get', 'set'], $this->about_['hooks']) as $hook) {
            $hooks[$hook] = ReflectionMethod::ofHook_($this->class, $this->name, $hook);
        }
        return $hooks;
    }
    public function getHook(PropertyHookType $type): ?ReflectionMethod { return $this->hasHook($type) ? ReflectionMethod::ofHook_($this->class, $this->name, $type->value) : null; }
    public function hasHook(PropertyHookType $type): bool { return in_array($type->value, $this->about_['hooks'], true); }
    public function getModifiers(): int { return ['public' => 1, 'protected' => 2, 'private' => 4][$this->about_['visibility']] | ($this->isStatic() ? 16 : 0) | ($this->isReadOnly() ? 128 : 0) | ($this->isAbstract() ? 64 : 0) | ($this->isFinal() ? 32 : 0) | ($this->isVirtual() ? 512 : 0) | ($this->isProtectedSet() ? 2048 : 0) | ($this->isPrivateSet() ? 4096 : 0); }
    public function hasDefaultValue(): bool { return $this->about_['hasDefault']; }
    public function getDefaultValue(): mixed
    {
        if (!$this->hasDefaultValue() && PHP_VERSION_ID >= 80500 && \TlaPhp\is_command_line()) {
            \TlaPhp\deprecated('ReflectionProperty::getDefaultValue() for a property without a default value is deprecated, use ReflectionProperty::hasDefaultValue() to check if the default value exists');
        }
        return $this->hasDefaultValue() ? \TlaPhp\reflect('default_property', $this->class, $this->name) : null;
    }
    public function getDocComment(): string|false { return $this->about_['doc']; }
    public function getDeclaringClass(): ReflectionClass { return ReflectionClass::of_($this->class); }
    public function setAccessible(bool $accessible): void { PHP_VERSION_ID >= 80500 && \TlaPhp\is_command_line() && \TlaPhp\deprecated('Method ReflectionProperty::setAccessible() is deprecated since 8.5, as it has no effect since PHP 8.1'); }
    public function getAttributes(?string $name = null, int $flags = 0): array { return $this->isDynamic() ? [] : ReflectionAttribute::list_(['property', $this->class, $this->name], $name, $flags, 'ReflectionProperty'); }
    public function __toString(): string { return $this->isDynamic() ? "Property [ <dynamic> public \${$this->name} ]\n" : \TlaPhp\reflect('text', ['property', $this->class, $this->name]); }
}

class ReflectionClassConstant implements Reflector
{
    const IS_PUBLIC = 1;
    const IS_PROTECTED = 2;
    const IS_PRIVATE = 4;
    const IS_FINAL = 32;
    public string $name = '';
    public string $class = '';
    protected array $about_ = [];

    public function __construct(object|string $class, string $constant)
    {
        $name = is_object($class) ? $class::class : ReflectionClass::need_($class);
        $this->about_ = \TlaPhp\reflect('constant', $name, $constant) ?? throw new ReflectionException("Constant {$name}::{$constant} does not exist");
        $this->name = $constant;
        $this->class = $this->about_['class'];
    }
    public function getName(): string { return $this->name; }
    public function getValue(): mixed { return \TlaPhp\constant($this->class, $this->name); }
    public function isPublic(): bool { return $this->about_['visibility'] === 'public'; }
    public function isProtected(): bool { return $this->about_['visibility'] === 'protected'; }
    public function isPrivate(): bool { return $this->about_['visibility'] === 'private'; }
    public function isFinal(): bool { return $this->about_['isFinal']; }
    public function isEnumCase(): bool { return $this->about_['isCase']; }
    public function isDeprecated(): bool { return $this->getAttributes(Deprecated::class) !== []; }
    public function hasType(): bool { return $this->about_['type'] !== null; }
    public function getType(): ?ReflectionType { return ReflectionType::make_($this->about_['type']); }
    public function getModifiers(): int { return ['public' => 1, 'protected' => 2, 'private' => 4][$this->about_['visibility']] | ($this->isFinal() ? 32 : 0); }
    public function getDocComment(): string|false { return $this->about_['doc']; }
    public function getDeclaringClass(): ReflectionClass { return ReflectionClass::of_($this->class); }
    public function getAttributes(?string $name = null, int $flags = 0): array { return ReflectionAttribute::list_(['constant', $this->class, $this->name], $name, $flags, 'ReflectionClassConstant'); }
    public function __toString(): string { return \TlaPhp\reflect('text', ['constant', $this->class, $this->name]); }
}
class ReflectionEnumUnitCase extends ReflectionClassConstant
{
    public function __construct(object|string $class, string $constant)
    {
        parent::__construct($class, $constant);
        if (!$this->isEnumCase()) {
            throw new ReflectionException("Constant {$this->class}::{$this->name} is not a case");
        }
    }
    public function getEnum(): ReflectionEnum { return new ReflectionEnum($this->class); }
    public function getValue(): UnitEnum { return \TlaPhp\constant($this->class, $this->name); }
}
class ReflectionEnumBackedCase extends ReflectionEnumUnitCase
{
    public function __construct(object|string $class, string $constant)
    {
        parent::__construct($class, $constant);
        if (!$this->getEnum()->isBacked()) {
            throw new ReflectionException("Enum case {$this->class}::{$this->name} is not a backed case");
        }
    }
    public function getBackingValue(): int|string { return $this->getValue()->value; }
}

final class ReflectionReference
{
    private string $id_ = '';
    private function __construct() {}
    public static function fromArrayElement(array $array, int|string $key): ?ReflectionReference
    {
        if (!array_key_exists($key, $array)) {
            throw new ReflectionException('Array key not found');
        }
        $id = \TlaPhp\reflect('reference', $array, $key);
        if ($id === null) {
            return null;
        }
        $reference = new self();
        $reference->id_ = $id;
        return $reference;
    }
    public function getId(): string { return $this->id_; }
}
class ReflectionClass implements Reflector
{
    const IS_IMPLICIT_ABSTRACT = 16;
    const IS_EXPLICIT_ABSTRACT = 64;
    const IS_FINAL = 32;
    const IS_READONLY = 65536;
    const SKIP_INITIALIZATION_ON_SERIALIZE = 8;
    const SKIP_DESTRUCTOR = 16;
    public string $name = '';
    protected ?object $object_ = null;

    public function __construct(object|string $objectOrClass)
    {
        $name = is_object($objectOrClass) ? $objectOrClass::class : ltrim($objectOrClass, '\\');
        if (!is_object($objectOrClass) && !class_exists($name) && !interface_exists($name, false) && !trait_exists($name, false) && !enum_exists($name, false)) {
            throw new ReflectionException("Class \"{$name}\" does not exist", -1);
        }
        $this->name = \TlaPhp\reflect('name', $name);
        $this->object_ = is_object($objectOrClass) && ($this instanceof ReflectionObject || !\TlaPhp\is_command_line()) ? $objectOrClass : null;
    }
    public static function need_(string $class): string
    {
        try {
            return (new ReflectionClass($class))->name;
        } catch (ReflectionException $exception) {
            throw new ReflectionException($exception->getMessage());
        }
    }
    /** That of an enum says more. */
    public static function of_(string $class): ReflectionClass { return enum_exists($class, false) ? new ReflectionEnum($class) : new ReflectionClass($class); }
    protected function about_(): array { return \TlaPhp\reflect('class', $this->name); }
    public function getName(): string { return $this->name; }
    public function getShortName(): string { $at = $this->inNamespace() ? strrpos($this->name, '\\') : false; return $at === false ? $this->name : substr($this->name, $at + 1); }
    public function getNamespaceName(): string { return !$this->inNamespace() ? '' : substr($this->name, 0, (int) strrpos($this->name, '\\')); }
    public function inNamespace(): bool { return str_contains($this->name, '\\') && !str_starts_with($this->name, '{closure'); }
    public function getFileName(): string|false { return \TlaPhp\reflect('file', $this->name); }
    public function getStartLine(): int|false { return $this->about_()['line']; }
    public function getEndLine(): int|false { return $this->about_()['end']; }
    public function getDocComment(): string|false { return $this->about_()['doc']; }
    public function getExtension(): ?object { return $this->getExtensionName() === false ? null : new ReflectionExtension($this->getExtensionName()); }
    public function getExtensionName(): string|false { return \TlaPhp\reflect('extension', $this->name); }
    public function isInterface(): bool { return $this->about_()['kind'] === 'interface'; }
    public function isEnum(): bool { return $this->about_()['kind'] === 'enum'; }
    public function isTrait(): bool { return $this->about_()['kind'] === 'trait'; }
    public function isAbstract(): bool { return $this->about_()['isAbstract']; }
    public function isFinal(): bool { return $this->about_()['isFinal']; }
    public function isReadOnly(): bool { return $this->about_()['isReadonly']; }
    public function isAnonymous(): bool { return $this->about_()['isAnonymous']; }
    public function isInternal(): bool { return $this->about_()['isInternal']; }
    public function isUserDefined(): bool { return !$this->about_()['isInternal']; }
    public function isInstantiable(): bool { return $this->about_()['kind'] === 'class' && !$this->about_()['isAbstract'] && ($this->getConstructor()?->isPublic() ?? true); }
    public function isCloneable(): bool { return $this->about_()['kind'] === 'class' && !$this->about_()['isAbstract'] && !is_a($this->name, Throwable::class, true) && (!$this->hasMethod('__clone') || $this->getMethod('__clone')->isPublic()); }
    public function isIterable(): bool { return $this->about_()['kind'] === 'class' && !$this->about_()['isAbstract'] && $this->implementsInterface(Traversable::class); }
    public function isIterateable(): bool { return $this->isIterable(); }
    public function getModifiers(): int { return ($this->about_()['isAbstract'] && $this->about_()['kind'] === 'class' ? 64 : 0) | ($this->about_()['isFinal'] ? 32 : 0) | ($this->about_()['isReadonly'] ? 65536 : 0); }
    public function implementsInterface(ReflectionClass|string $interface): bool
    {
        $name = $interface instanceof ReflectionClass ? $interface->name : $interface;
        if (!interface_exists($name)) {
            throw new ReflectionException(class_exists($name, false) || trait_exists($name, false) ? "{$name} is not an interface" : "Interface \"{$name}\" does not exist", 0);
        }
        return is_a($this->name, $name, true);
    }
    public function isSubclassOf(ReflectionClass|string $class): bool { return is_subclass_of($this->name, $class instanceof ReflectionClass ? $class->name : self::need_($class)); }
    public function isInstance(object $object): bool { return $object instanceof $this->name; }
    public function getParentClass(): ReflectionClass|false { return $this->about_()['parent'] === null ? false : new ReflectionClass($this->about_()['parent']); }
    public function getInterfaceNames(): array { return $this->about_()['interfaces']; }
    public function getInterfaces(): array { return self::all_($this->about_()['interfaces']); }
    public function getTraitNames(): array { return $this->about_()['traits']; }
    public function getTraits(): array { return self::all_($this->about_()['traits']); }
    public function getTraitAliases(): array { return \TlaPhp\reflect('aliases', $this->name); }
    private static function all_(array $names): array
    {
        $classes = [];
        foreach ($names as $name) {
            $classes[$name] = new ReflectionClass($name);
        }
        return $classes;
    }
    public function getConstructor(): ?ReflectionMethod { return $this->hasMethod('__construct') ? $this->getMethod('__construct') : null; }
    public function hasMethod(string $name): bool
    {
        // One of a parent is there too, although nothing else sees it when it is private.
        for ($class = $this->name; $class !== false; $class = get_parent_class($class)) {
            if (method_exists($class, $name)) {
                return true;
            }
        }
        return false;
    }
    public function getMethod(string $name): ReflectionMethod { return $this->name === 'Closure' && strcasecmp($name, '__invoke') === 0 ? ReflectionMethod::ofInvoke_($this->object_) : ($this->object_ instanceof Closure ? new ReflectionMethod($this->object_, $name) : new ReflectionMethod($this->name, $name)); }
    public function getMethods(?int $filter = null): array
    {
        $methods = \TlaPhp\reflect('methods', $this->name, $filter);
        if ($this->name === 'Closure' && ($filter === null || ($filter & ReflectionMethod::IS_PUBLIC) !== 0)) {
            $methods[] = ReflectionMethod::ofInvoke_($this->object_);
        }
        return $methods;
    }
    public function hasProperty(string $name): bool { return in_array($name, array_column($this->about_()['properties'], 1), true) || ($this->object_ !== null && !$this->object_ instanceof Closure && array_key_exists($name, get_object_vars($this->object_))); }
    public function getProperty(string $name): ReflectionProperty
    {
        if (!$this->hasProperty($name) && str_contains($name, '::')) {
            [$class, $property] = explode('::', $name, 2);
            if (!class_exists($class) && !interface_exists($class, false) && !trait_exists($class, false)) {
                throw new ReflectionException('Class "' . (PHP_VERSION_ID < 80400 ? strtolower($class) : $class) . '" does not exist', -1);
            }
            if (!is_a($this->name, $class, true)) {
                throw new ReflectionException("Fully qualified property name {$class}::\${$property} does not specify a base class of {$this->name}", -1);
            }
            return property_exists($class, $property) ? new ReflectionProperty($class, $property) : throw new ReflectionException("Property {$this->name}::\${$property} does not exist");
        }
        return $this->hasProperty($name) ? new ReflectionProperty($this->object_ ?? $this->name, $name) : throw new ReflectionException("Property {$this->name}::\${$name} does not exist");
    }
    public function getProperties(?int $filter = null): array
    {
        $names = array_column($this->about_()['properties'], 1);
        if ($this instanceof ReflectionObject && $this->object_ !== null) {
            $names = array_unique([...$names, ...array_map(strval(...), array_keys(get_object_vars($this->object_)))]);
        }
        $properties = [];
        foreach ($names as $name) {
            $property = new ReflectionProperty($this instanceof ReflectionObject ? $this->object_ ?? $this->name : $this->name, $name);
            if ($filter === null || ($property->getModifiers() & $filter) !== 0) {
                $properties[] = $property;
            }
        }
        return $properties;
    }
    public function getDefaultProperties(): array { return \TlaPhp\reflect('defaults', $this->name); }
    public function getStaticPropertyValue(string $name, mixed $default = null): mixed
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError(__METHOD__ . '() expects at most 2 arguments, ' . func_num_args() . ' given');
        }
        if (!$this->hasStatic_($name) || (func_num_args() > 1 && !\TlaPhp\reflect('is_static_set', $this->name, $name))) {
            return func_num_args() > 1 ? $default : throw new ReflectionException("Property {$this->name}::\${$name} does not exist");
        }
        if (!\TlaPhp\reflect('is_static_set', $this->name, $name)) {
            throw new Error('Typed property ' . $this->getProperty($name)->class . "::\${$name} must not be accessed before initialization");
        }
        return \TlaPhp\reflect('static', $this->name, $name);
    }
    public function setStaticPropertyValue(string $name, mixed $value): void { \TlaPhp\reflect('set_static', $this->hasStatic_($name) ? $this->name : throw new ReflectionException("Class {$this->name} does not have a property named {$name}"), $name, $value); }
    public function getStaticProperties(): array
    {
        $values = [];
        foreach ($this->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            if ($property->isInitialized()) {
                $values[$property->name] = $property->getValue();
            }
        }
        return $values;
    }
    private function hasStatic_(string $name): bool { return $this->hasProperty($name) && $this->getProperty($name)->isStatic(); }
    private function __clone(): void {}
    public function hasConstant(string $name): bool { return in_array($name, array_column($this->about_()['constants'], 1), true); }
    public function getConstant(string $name): mixed
    {
        if (PHP_VERSION_ID >= 80500 && !$this->hasConstant($name)) {
            \TlaPhp\deprecated('ReflectionClass::getConstant() for a non-existent constant is deprecated, use ReflectionClass::hasConstant() to check if the constant exists');
        }
        return $this->hasConstant($name) ? (new ReflectionClassConstant($this->name, $name))->getValue() : false;
    }
    public function getReflectionConstant(string $name): ReflectionClassConstant|false { return $this->hasConstant($name) ? new ReflectionClassConstant($this->name, $name) : false; }
    public function getReflectionConstants(?int $filter = null): array
    {
        $constants = [];
        foreach ($this->about_()['constants'] as [, $name]) {
            $constant = new ReflectionClassConstant($this->name, $name);
            if ($filter === null || ($constant->getModifiers() & $filter) !== 0) {
                $constants[] = $constant;
            }
        }
        return $constants;
    }
    public function getConstants(?int $filter = null): array
    {
        $values = [];
        foreach ($this->getReflectionConstants($filter) as $constant) {
            $values[$constant->name] = $constant->getValue();
        }
        return $values;
    }
    public function newInstance(mixed ...$args): object { return $this->newInstanceArgs($args); }
    public function newInstanceArgs(array $args = []): object
    {
        if ($args !== [] && $this->getConstructor() === null) {
            throw new ReflectionException("Class {$this->name} does not have a constructor, so you cannot pass any constructor arguments");
        }
        if ($this->getConstructor()?->isPublic() === false) {
            throw new ReflectionException("Access to non-public constructor of class {$this->name}");
        }
        return \TlaPhp\construct($this->name, $args);
    }
    public function newInstanceWithoutConstructor(): object
    {
        if ((\TlaPhp\is_command_line() || $this->name === 'BcMath\\Number') && $this->isInternal() && $this->isFinal() && !$this->isEnum() && !in_array($this->name, self::PLAIN_, true)) {
            throw new ReflectionException("Class {$this->name} is an internal class marked as final that cannot be instantiated without invoking its constructor");
        }
        return \TlaPhp\construct($this->name, null);
    }
    /** The final classes of PHP whose objects need no constructor. */
    private const PLAIN_ = ['Attribute', 'ReturnTypeWillChange', 'AllowDynamicProperties', 'SensitiveParameter', 'SensitiveParameterValue', 'Override', 'Deprecated', 'NoDiscard', 'DelayedTargetValidation', 'Uri\WhatWg\UrlValidationError', 'StreamBucket', 'Directory'];
    /** PHP 8.4: filled in when a property that it does not have yet is used. */
    public function newLazyGhost(callable $initializer, int $options = 0): object
    {
        if (\TlaPhp\is_command_line()) {
            return \TlaPhp\lazies(__FUNCTION__, $this->name, $initializer, $options);
        }
        $this->needOwn_($options);
        return \TlaPhp\lazy(\TlaPhp\blank($this->name), self::fillsIn_($initializer), 'ghost', ($options & self::SKIP_INITIALIZATION_ON_SERIALIZE) !== 0);
    }
    private function needOwn_(int $options): void
    {
        for ($class = $this; $class; $class = $class->getParentClass()) {
            if ($class->isInternal() && $class->getName() !== 'stdClass') {
                throw new Error($class->getName() === $this->name ? "Cannot make instance of internal class lazy: {$this->name} is internal" : "Cannot make instance of internal class lazy: {$this->name} inherits internal class " . $class->getName());
            }
        }
        if (($options & ~self::SKIP_INITIALIZATION_ON_SERIALIZE) !== 0) {
            \TlaPhp\unsupported('These options of a lazy object are not modelled');
        }
    }
    public function newLazyProxy(callable $factory, int $options = 0): object
    {
        if (\TlaPhp\is_command_line()) {
            return \TlaPhp\lazies(__FUNCTION__, $this->name, $factory, $options);
        }
        $this->needOwn_($options);
        return \TlaPhp\lazy(\TlaPhp\blank($this->name), self::standsFor_($factory), 'proxy', ($options & self::SKIP_INITIALIZATION_ON_SERIALIZE) !== 0);
    }
    /** What fills in a ghost, for an object that a state can hold. */
    private static function fillsIn_(callable $initializer): Closure
    {
        return static function (object $ghost) use ($initializer): void {
            \TlaPhp\fill_defaults($ghost);
            if ($initializer($ghost) !== null) {
                throw new TypeError('Lazy object initializer must return NULL or no value');
            }
        };
    }
    private static function standsFor_(callable $factory): Closure
    {
        return static function (object $proxy) use ($factory): void {
            // It becomes the object: what could tell which of the two it has is refused.
            $made = $factory($proxy);
            if (!is_object($made) || !$proxy instanceof $made) {
                throw new TypeError('Lazy proxy factory must return an instance of a class compatible with ' . $proxy::class . ', ' . get_debug_type($made) . ' returned');
            }
            if (\TlaPhp\is_lazy($made)) {
                throw new Error('Lazy proxy factory must return a non-lazy object');
            }
            if (method_exists($made, '__destruct') || ($made::class !== $proxy::class && (method_exists($made, '__get') || method_exists($made, '__set') || method_exists($made, '__isset') || method_exists($made, '__unset')))) {
                \TlaPhp\unsupported('A lazy proxy of ' . $made::class . ' is not modelled, because of its destructor or its methods such as __get()');
            }
            foreach (\TlaPhp\values($made) as $name => $value) {
                \TlaPhp\write_property($proxy, $name, $value);
            }
        };
    }
    public function isUninitializedLazyObject(object $object): bool { return \TlaPhp\is_lazy($object); }
    public function initializeLazyObject(object $object): object
    {
        if (\TlaPhp\is_command_line()) {
            return \TlaPhp\lazies(__FUNCTION__, $this->name, $object);
        }
        \TlaPhp\wake($object);
        return $object;
    }
    public function markLazyObjectAsInitialized(object $object): object { return \TlaPhp\lazies(__FUNCTION__, $this->name, $object); }
    public function getLazyInitializer(object $object): ?callable { return !\TlaPhp\is_lazy($object) ? null : $this->askLazy_(__FUNCTION__, $object); }
    public function resetAsLazyGhost(object $object, callable $initializer, int $options = 0): void { \TlaPhp\lazies(__FUNCTION__, $this->name, $object, \TlaPhp\is_command_line() ? $initializer : self::fillsIn_($initializer), $options); }
    public function resetAsLazyProxy(object $object, callable $factory, int $options = 0): void { \TlaPhp\lazies(__FUNCTION__, $this->name, $object, \TlaPhp\is_command_line() ? $factory : self::standsFor_($factory), $options); }
    private function askLazy_(string $method, mixed ...$args): mixed
    {
        return \TlaPhp\is_command_line() ? \TlaPhp\lazies($method, $this->name, ...$args) : \TlaPhp\unsupported("{$method}() is not modelled");
    }
    public function getAttributes(?string $name = null, int $flags = 0): array { return ReflectionAttribute::list_(['class', $this->name], $name, $flags, 'ReflectionClass'); }
    public function __toString(): string { return \TlaPhp\reflect('text', ['class', $this->name], $this instanceof ReflectionObject ? $this->object_ : null); }
}
class ReflectionObject extends ReflectionClass { public function __construct(object $object) { parent::__construct($object); } }
class ReflectionEnum extends ReflectionClass
{
    public function __construct(object|string $objectOrClass)
    {
        parent::__construct($objectOrClass);
        if (!$this->isEnum()) {
            throw new ReflectionException("Class \"{$this->name}\" is not an enum", -1);
        }
    }
    public function isBacked(): bool { return $this->about_()['backing'] !== null; }
    public function getBackingType(): ?ReflectionNamedType { return ReflectionType::make_($this->about_()['backing']); }
    public function hasCase(string $name): bool { return in_array($name, $this->about_()['cases'], true); }
    public function isCase(string $name): bool { return $this->hasCase($name); }
    public function getCase(string $name): ReflectionEnumUnitCase
    {
        if (!$this->hasCase($name)) {
            throw new ReflectionException($this->hasConstant($name) ? "{$this->name}::{$name} is not a case" : "Case {$this->name}::{$name} does not exist");
        }
        return $this->isBacked() ? new ReflectionEnumBackedCase($this->name, $name) : new ReflectionEnumUnitCase($this->name, $name);
    }
    public function getCases(): array
    {
        $cases = [];
        foreach ($this->about_()['cases'] as $name) {
            $cases[] = $this->getCase($name);
        }
        return $cases;
    }
}

final class ReflectionGenerator
{
    private Generator $generator_;

    public function __construct(Generator $generator)
    {
        PHP_VERSION_ID < 80400 && \TlaPhp\reflect('generator', 'line', $generator);
        $this->generator_ = $generator;
    }
    public function getExecutingLine(): int { return \TlaPhp\reflect('generator', 'line', $this->generator_); }
    public function getExecutingFile(): string { return \TlaPhp\reflect('generator', 'file', $this->generator_); }
    public function getTrace(int $options = DEBUG_BACKTRACE_PROVIDE_OBJECT): array { return \TlaPhp\reflect('generator', 'trace', $this->generator_, $options); }
    public function getFunction(): ReflectionFunctionAbstract
    {
        PHP_VERSION_ID < 80400 && \TlaPhp\reflect('generator', 'line', $this->generator_);
        $target = \TlaPhp\reflect('generator', 'function', $this->generator_);
        return $target[0] === 'method' ? new ReflectionMethod($target[1], $target[2]) : new ReflectionFunction($target[1]);
    }
    public function getThis(): ?object { return \TlaPhp\reflect('generator', 'this', $this->generator_); }
    public function getExecutingGenerator(): Generator { return \TlaPhp\reflect('generator', 'executing', $this->generator_); }
    /** @since 8.4 */
    public function isClosed(): bool { return \TlaPhp\reflect('generator', 'is_closed', $this->generator_); }
    private function __clone(): void {}
}

final class ReflectionFiber
{
    private Fiber $fiber_;

    public function __construct(Fiber $fiber) { $this->fiber_ = $fiber; }
    public function getFiber(): Fiber { return $this->fiber_; }
    public function getExecutingFile(): ?string { return \TlaPhp\reflect('fiber', 'file', $this->fiber_); }
    public function getExecutingLine(): ?int { return \TlaPhp\reflect('fiber', 'line', $this->fiber_); }
    public function getCallable(): callable { return \TlaPhp\reflect('fiber', 'callable', $this->fiber_); }
    public function getTrace(int $options = DEBUG_BACKTRACE_PROVIDE_OBJECT): array { return \TlaPhp\reflect('fiber', 'trace', $this->fiber_, $options); }
    private function __clone(): void {}
}

class ReflectionExtension implements Reflector
{
    public string $name = '';

    public function __construct(string $name)
    {
        $this->name = \TlaPhp\reflect('of_extension', 'name', $name) ?? throw new ReflectionException("Extension \"{$name}\" does not exist");
    }
    public function getName(): string { return $this->name; }
    public function getVersion(): ?string { return \TlaPhp\reflect('of_extension', 'version', $this->name); }
    public function getFunctions(): array
    {
        $functions = [];
        foreach (\TlaPhp\reflect('of_extension', 'functions', $this->name) as $name) {
            $functions[$name] = new ReflectionFunction($name);
        }
        return $functions;
    }
    public function getConstants(): array { return \TlaPhp\reflect('of_extension', 'constants', $this->name); }
    public function getINIEntries(): array { return \TlaPhp\reflect('of_extension', 'settings', $this->name); }
    public function getClasses(): array
    {
        $classes = [];
        foreach ($this->getClassNames() as $name) {
            $classes[$name] = ReflectionClass::of_($name);
        }
        return $classes;
    }
    public function getClassNames(): array { return \TlaPhp\reflect('of_extension', 'classes', $this->name); }
    public function getDependencies(): array { return \TlaPhp\reflect('of_extension', 'dependencies', $this->name); }
    public function info(): void { echo \TlaPhp\reflect('of_extension', 'info', $this->name); }
    public function isPersistent(): bool { return \TlaPhp\reflect('of_extension', 'is_persistent', $this->name); }
    public function isTemporary(): bool { return \TlaPhp\reflect('of_extension', 'is_temporary', $this->name); }
    public function __toString(): string { return \TlaPhp\reflect('of_extension', 'text', $this->name); }
    private function __clone(): void {}
}

class ReflectionZendExtension implements Reflector
{
    public string $name = '';

    public function __construct(string $name)
    {
        if (\TlaPhp\reflect('has_zend_extension', $name)) {
            \TlaPhp\unsupported("The extension {$name} is not modelled");
        }
        throw new ReflectionException("Zend Extension \"{$name}\" does not exist");
    }
    public function getName(): string { return $this->name; }
    public function getVersion(): string { return ''; }
    public function getAuthor(): string { return ''; }
    public function getURL(): string { return ''; }
    public function getCopyright(): string { return ''; }
    public function __toString(): string { return ''; }
    private function __clone(): void {}
}
}
