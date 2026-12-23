<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TlaPhp\Php\Attribute\Range;
use TlaPhp\Php\Attribute\Values;
use TlaPhp\Php\DocTypeParser;
use TlaPhp\Php\Kind;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\ClassDef;
use TlaPhp\Php\Run\FunctionDef;
use TlaPhp\Php\Run\HostObjects;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Run\Thrown;
use TlaPhp\Php\Run\Types;
use TlaPhp\Php\TranslationFailure;

/** The arguments to try for each parameter: from attributes, PHPDoc, or types with few values. */
final class Domains
{
    private const int MAX_CALLS = 100_000;
    /** Interfaces whose methods a stand-in cannot answer one by one. */
    private const array STAND_INS_OF_THE_LANGUAGE = ['traversable' => true, 'iterator' => true, 'iteratoraggregate' => true, 'countable' => true, 'arrayaccess' => true, 'jsonserializable' => true, 'stringable' => true, 'throwable' => true, 'datetimeinterface' => true, 'unitenum' => true, 'backedenum' => true];

    /** @var list<string> classes being built, to refuse one that needs itself */
    private array $building = [];

    /** Where the names in attributes of functions without a class belong to. */
    public ?ClassDef $functions = null;

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /**
     * @return list<list<mixed>> every list of arguments; objects in them must be copied before use
     * @throws TranslationFailure with every parameter that has no values
     */
    public function getArguments(FunctionDef $method): array
    {
        $lists = [[]];
        $errors = [];
        // Such a method can do something else when it is called without the arguments that it does not need.
        $shorter = [];
        $needed = 0;
        foreach ($method->readsAllArguments() ? $method->params : [] as $index => $param) {
            $needed = $param->default === null && !$param->variadic ? $index + 1 : $needed;
        }
        if ($method->readsAllArguments() && ($method->params === [] || !$method->params[array_key_last($method->params)]->variadic)) {
            $this->interpreter->notes["{$method->getLabel()} is called without more arguments than it declares"] = true;
        }
        foreach ($method->params as $index => $param) {
            if ($method->readsAllArguments() && $index >= $needed && !$param->variadic) {
                array_push($shorter, ...$lists);
            }
            if ($param->variadic) {
                $this->interpreter->notes["{$method->getLabel()} is called without values for its variadic parameter"] = true;
                break;
            }
            try {
                $values = $this->getValues($param, $method);
            } catch (PhpSourceError|TranslationFailure $error) {
                array_push($errors, ...($error instanceof TranslationFailure ? $error->errors : [$error]));
                continue;
            }
            $scope = $method->class ?? $this->functions;
            if ($param->default !== null && $scope !== null && !in_array($default = $this->interpreter->evaluateConstant($param->default, $scope), $values, true) && !$default instanceof Obj && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $this->interpreter->notes[self::sayNeverLeftOut($param->var->name, $method->getLabel())] = true;
            }
            if (count($lists) * count($values) > self::MAX_CALLS) {
                throw $this->fail("{$method->getLabel()} has more than " . self::MAX_CALLS . ' combinations of arguments; make their ranges smaller', $param, $method);
            }
            $next = [];
            foreach ($lists as $list) {
                foreach ($values as $value) {
                    $next[] = [...$list, $value];
                }
            }
            $lists = $next;
        }
        if ($errors !== []) {
            throw new TranslationFailure($errors);
        }
        return [...$shorter, ...$lists];
    }

    /** What the report says of a default value that is not among the values to try. */
    public static function sayNeverLeftOut(string $parameter, string $method): string
    {
        return "\${$parameter} of {$method} always gets one of its values, and its default is none of them: add it, if callers leave it out";
    }

    private function fail(string $reason, Node $node, FunctionDef $method): PhpSourceError
    {
        return new PhpSourceError($reason, $method->file, $node->getStartLine());
    }

    /** @return non-empty-list<mixed> */
    private function getValues(Node\Param $param, FunctionDef $method): array
    {
        $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '';
        $native = $param->type;
        $isNullable = $native instanceof Node\NullableType;
        $native = $native instanceof Node\NullableType ? $native->type : $native;
        foreach ($this->interpreter->natives->readAttributes($param->attrGroups, $method->class ?? $this->functions) as [$attribute, $args]) {
            if ($attribute === Values::class) {
                return $args === [] ? throw $this->fail('#[Values] needs at least one value', $param, $method) : $this->asNumbers(array_values($args), $param, $method);
            }
            if ($attribute === Range::class) {
                [$min, $max] = [$args['min'] ?? $args[0] ?? null, $args['max'] ?? $args[1] ?? null];
                if (!is_int($min) || !is_int($max) || $min > $max || $max - $min > self::MAX_CALLS) {
                    throw $this->fail('#[Range] needs two integers, the smaller first and not far apart', $param, $method);
                }
                return $this->asNumbers([...range($min, $max), ...($isNullable ? [null] : [])], $param, $method);
            }
        }
        $text = DocTypeParser::findTag($method->node->getDocComment()?->getText(), 'param', $name)
            ?? DocTypeParser::findTag($param->getDocComment()?->getText(), 'var');
        $doc = $text === null ? null : DocTypeParser::parse($text, static fn () => null);
        if ($doc !== null) {
            $values = $doc->values ?? ($doc->kind === Kind::Int && $doc->min !== null && $doc->max !== null && $doc->max - $doc->min <= self::MAX_CALLS ? range($doc->min, $doc->max) : null);
            if ($values !== null && $values !== []) {
                return [...$values, ...($doc->nullable || $isNullable ? [null] : [])];
            }
        }
        $reason = null;
        $values = $this->getValuesOf($native, $method, $reason);
        if ($values === null && $text !== null) {
            $values = $this->getDocumentedValues($text, $method, $reason);
        }
        if ($values !== null && $values !== []) {
            return self::unique([...$values, ...($isNullable ? [null] : [])]);
        }
        $scope = $method->class ?? $this->functions;
        if ($param->default !== null && $scope !== null) {
            $this->interpreter->notes["\${$name} of {$method->getLabel()} only has its default value, for lack of #[Range] or #[Values]"] = true;
            return [$this->interpreter->evaluateConstant($param->default, $scope)];
        }
        $documented = $text === null ? null : (preg_match('~^[^$]*?(?=\s+\$|\s*$)~', (string) strtok($text, "\n"), $match) === 1 ? trim($match[0]) : null);
        $shown = $param->type !== null ? Types::show($param->type) : ($documented === null || $documented === '' ? 'of any type' : "{$documented} in its PHPDoc");
        throw $this->fail($reason ?? "\${$name} is {$shown}, which has no finite set of values to try. Use #[Values(...)]" . (preg_match('~^int(eger)?( in its PHPDoc)?$~', $shown) === 1 ? ", #[Range(min, max)] or `@param int<min, max> \${$name}`" : ''), $param, $method);
    }

    /**
     * What an attribute says for a parameter that takes a number of BcMath, as such numbers: a text or an integer cannot be passed there.
     *
     * @param non-empty-list<mixed> $values
     * @return non-empty-list<mixed>
     */
    private function asNumbers(array $values, Node\Param $param, FunctionDef $method): array
    {
        $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
        if (!$type instanceof Node\Name || strcasecmp($type->toString(), HostObjects::NUMBER) !== 0) {
            return $values;
        }
        foreach ($values as $key => $value) {
            if (is_float($value)) {
                throw $this->fail('A number of BcMath is not made of the float ' . Memory::show($value, $this->interpreter) . ", which is not exact: write it as a text, such as '0.10'", $param, $method);
            }
            if (is_string($value) || is_int($value)) {
                try {
                    $values[$key] = $this->interpreter->instantiate($this->interpreter->need(HostObjects::NUMBER), [$value]);
                } catch (Thrown) {
                    throw $this->fail(Memory::show($value, $this->interpreter) . ' is no number of BcMath', $param, $method);
                }
            }
        }
        return $values;
    }

    /** @return list<mixed>|null */
    private function getValuesOf(?Node $type, FunctionDef $method, ?string &$reason): ?array
    {
        if ($type instanceof Node\Identifier) {
            return match ($type->toLowerString()) {
                'bool' => [false, true],
                'true' => [true],
                'false' => [false],
                'null' => [null],
                default => null,
            };
        }
        if ($type instanceof Node\NullableType) {
            $values = $this->getValuesOf($type->type, $method, $reason);
            return $values === null ? null : [...$values, null];
        }
        if ($type instanceof Node\UnionType) {
            $values = [];
            foreach ($type->types as $one) {
                $some = $this->getValuesOf($one, $method, $reason);
                if ($some === null) {
                    return null;
                }
                array_push($values, ...$some);
            }
            return $values;
        }
        if (!$type instanceof Node\Name || in_array($type->toLowerString(), ['closure', 'stdclass'], true)) {
            return null;
        }
        $class = match ($type->toLowerString()) {
            'self', 'static' => $method->class,
            default => $this->interpreter->need($type->toString()),
        };
        if ($class === null || $class->name === HostObjects::NUMBER) {
            return null;
        }
        if ($class->isEnum()) {
            return array_map(fn (string $case) => $this->interpreter->case($class, $case), array_map(strval(...), array_keys($class->cases)));
        }
        $classes = $class->isAbstract() ? $this->getImplementations($class) : [$class];
        if ($classes === [] && $class->node instanceof Node\Stmt\Interface_ && isset(self::STAND_INS_OF_THE_LANGUAGE[strtolower($class->name)])) {
            $reason = "Nothing in {$this->interpreter->program->getMainFileName()} implements {$class->name}, and PHP itself calls its methods, so there is no object to pass: write a class there that does";
            return null;
        }
        $static = array_filter($class->methods, static fn (FunctionDef $one) => $one->isStatic);
        if ($classes === [] && $class->node instanceof Node\Stmt\Interface_ && $static !== []) {
            $reason = "Nothing in {$this->interpreter->program->getMainFileName()} implements {$class->name}, and a stand-in cannot answer its static method " . reset($static)->name . '(): write a class there that does';
            return null;
        }
        if ($classes === [] && $class->node instanceof Node\Stmt\Interface_) {
            $this->interpreter->notes["Nothing in {$this->interpreter->program->getMainFileName()} implements {$class->name}, so a stand-in was passed: each call to it returns any value of its return type, changes nothing and throws nothing. An error found this way may need an answer that the real one never gives"] = true;
            return [$this->interpreter->make($class, $this->interpreter->getDefaults($class))];
        }
        if ($classes === []) {
            $reason = "Nothing in {$this->interpreter->program->getMainFileName()} extends {$class->name}, which is abstract, so there is no object to pass: write a class there that does";
            return null;
        }
        $objects = [];
        foreach ($classes as $one) {
            array_push($objects, ...$this->build($one));
        }
        return $objects;
    }

    /**
     * The values of a type in PHPDoc, which may name what the native type does not say.
     *
     * @return list<mixed>|null
     */
    private function getDocumentedValues(string $text, FunctionDef $method, ?string &$reason): ?array
    {
        if (preg_match('~^(?:[^\s<>{}()|&\[\]]|\s*\|\s*)+(?=\s|$)~', $text, $match) !== 1) {
            return null;
        }
        $values = [];
        foreach (preg_split('~\s*\|\s*~', trim($match[0])) ?: [] as $name) {
            if ($name !== '' && $name[0] === '?') {
                $values[] = null;
                $name = substr($name, 1);
            }
            $known = DocTypeParser::parse($name, static fn () => null);
            if ($known?->values !== null) {
                array_push($values, ...$known->values);
                continue;
            }
            if (preg_match('~^\\\\?[a-zA-Z_\x80-\xff][\w\x80-\xff\\\\]*$~', $name) !== 1) {
                return null;
            }
            $type = match (strtolower($name)) {
                'bool', 'boolean' => new Node\Identifier('bool'),
                'true', 'false', 'null', 'void' => new Node\Identifier(strtolower($name)),
                'self', 'static' => new Node\Name(strtolower($name)),
                'int', 'integer', 'float', 'double', 'string', 'array', 'list', 'mixed', 'callable', 'object', 'iterable', 'resource', 'scalar', 'numeric', 'never' => null,
                default => $this->interpreter->program->find($this->interpreter->program->resolveName($name, $method->file)) === null
                    ? null : new Node\Name\FullyQualified($this->interpreter->program->resolveName($name, $method->file)),
            };
            $some = $type === null ? null : $this->getValuesOf($type, $method, $reason);
            if ($some === null) {
                return null;
            }
            array_push($values, ...$some);
        }
        return $values;
    }

    /**
     * What a method of an interface may return, when nothing implements it.
     *
     * @return non-empty-list<mixed>
     */
    public function getAnswers(FunctionDef $method, Obj $object): array
    {
        $type = $method->returnType;
        $text = DocTypeParser::findTag($method->node->getDocComment()?->getText(), 'return');
        if (($type instanceof Node\Identifier && $type->toLowerString() === 'void') || ($type === null && $text !== null && preg_match('~^void\b~', $text) === 1)) {
            return [null];
        }
        $names = $type instanceof Node\Name ? [$type->toLowerString()] : [];
        if ($text !== null && preg_match('~^(\$this|static|self)(?=\s|$)~', $text, $match) === 1) {
            $names[] = $match[1];
        }
        if (array_intersect($names, ['$this', 'static', 'self']) !== []) {
            return [$object];
        }
        $reason = null;
        $values = null;
        $known = $text === null ? null : DocTypeParser::parse($text, static fn () => null);
        if ($known !== null) {
            $values = $known->values ?? ($known->min !== null && $known->max !== null && $known->max - $known->min < 1000 ? range($known->min, $known->max) : null);
            $values = $values === null || !$known->nullable ? $values : [...$values, null];
        }
        $values ??= $this->getValuesOf($type, $method, $reason);
        $values ??= $text === null ? null : $this->getDocumentedValues($text, $method, $reason);
        if ($values === null || $values === []) {
            $shown = $type === null ? 'does not say what it returns' : 'returns ' . Types::show($type) . ', which has no finite set of values to try';
            throw $this->interpreter->unsupported($reason ?? "Nothing in {$this->interpreter->program->getMainFileName()} implements {$object->class}, and {$method->getLabel()} {$shown}. Write a class there that implements it; Model::choose([...]) in it tries each value");
        }
        return self::unique($values);
    }

    /**
     * @param non-empty-list<mixed> $values
     * @return non-empty-list<mixed>
     */
    private static function unique(array $values): array
    {
        $found = [];
        foreach ($values as $value) {
            if (!in_array($value, $found, true)) {
                $found[] = $value;
            }
        }
        return $found;
    }

    /** @return list<ClassDef> the classes of the checked file that can stand for an interface */
    private function getImplementations(ClassDef $wanted): array
    {
        // The adapters say which of their classes does it.
        $model = $wanted->constants['MODELLED_BY'][0] ?? null;
        if ($model instanceof Expr\ClassConstFetch && $model->class instanceof Node\Name) {
            return [$this->interpreter->need($model->class->toString())];
        }
        $found = [];
        foreach ($this->interpreter->program->getClassesIn('') as $name) {
            $class = $this->interpreter->need($name);
            if (!$class->isAbstract() && !$class->isEnum() && $class->isA($wanted->name)) {
                $found[] = $class;
            }
        }
        return $found;
    }

    /** @return list<mixed> an object for each list of arguments its constructor accepts */
    private function build(ClassDef $class): array
    {
        if (in_array($class->name, $this->building, true)) {
            throw new PhpSourceError("Building {$class->name} needs another {$class->name}: say what to pass with #[Values(...)]", $class->file, $class->node->getStartLine());
        }
        $constructor = $class->getMethod('__construct');
        if ($constructor === null) {
            return [$this->interpreter->instantiate($class, [])];
        }
        $this->building[] = $class->name;
        $objects = [];
        foreach ($this->getArguments($constructor) as $arguments) {
            try {
                $objects[] = $this->interpreter->instantiate($class, $arguments);
            } catch (Thrown $thrown) {
                // Not a value of the class.
                if ($this->interpreter->isInstance($thrown->object, 'Error')) {
                    $this->interpreter->notes["An object of {$class->name} was not tried, because its constructor throws {$thrown->object->class}: " . ($thrown->object->props['message'] ?? '')] = true;
                }
            }
        }
        array_pop($this->building);
        return $objects;
    }
}
