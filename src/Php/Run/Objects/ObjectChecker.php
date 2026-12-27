<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use PhpParser\Node;
use PhpParser\NodeFinder;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Config\ConfigParser;
use TlaPhp\Eval\Model;
use TlaPhp\Php\Attribute\Always;
use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Eventually;
use TlaPhp\Php\Attribute\Fair;
use TlaPhp\Php\Attribute\Ignore;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Refines;
use TlaPhp\Php\Attribute\View;
use TlaPhp\Php\CheckerOutput;
use TlaPhp\Php\DocTypeParser;
use TlaPhp\Php\Kind;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Promise;
use TlaPhp\Php\Report;
use TlaPhp\Php\Run\AttributeRules;
use TlaPhp\Php\Run\Budget;
use TlaPhp\Php\Run\ClassDef;
use TlaPhp\Php\Run\Exited;
use TlaPhp\Php\Run\FunctionDef;
use TlaPhp\Php\Run\Halt;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Lambda;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Run\Plain;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\Scope;
use TlaPhp\Php\Run\Thrown;
use TlaPhp\Php\Run\World\Copier;
use TlaPhp\Php\Throws;
use TlaPhp\Php\TranslationFailure;
use TlaPhp\Php\Type;
use TlaPhp\Php\Writes;
use TlaPhp\Syntax\Parser;

/**
 * Checks a class that has no exact translation to TLA+, by running its code in
 * the interpreter: from every state it reaches, every public method is called
 * with every argument. Temporal properties are checked by TLA-PHP's model
 * checker on the graph of these states.
 */
final class ObjectChecker
{
    private const array PURE_FUNCTIONS = ['count', 'in_array', 'array_key_exists', 'array_search', 'array_keys', 'array_values', 'array_sum', 'array_key_first', 'array_key_last', 'min', 'max', 'abs', 'intdiv', 'strlen', 'is_null', 'is_int', 'is_string', 'is_bool', 'is_array', 'str_contains', 'str_starts_with', 'str_ends_with'];
    /** How many states may be cut off for each one that --max-states allows. */
    private const int OUTSIDE = 5;
    private const array MARKS = [Invariant::class, Constraint::class, Eventually::class, Ignore::class, Fair::class, Always::class, View::class, Refines::class];

    private readonly Interpreter $interpreter;
    private readonly ClassDef $class;
    private readonly Domains $domains;
    private readonly Choices $choices;

    /** @var array<string, FunctionDef> by lowercase name */
    private array $actions = [];
    /** @var array<string, list<list<mixed>>> the arguments to try, by action */
    private array $arguments = [];
    /** @var array<string, FunctionDef> */
    private array $invariants = [];
    /** @var array<string, FunctionDef> */
    private array $constraints = [];
    /** @var array<string, array{FunctionDef, ?FunctionDef}> what must happen, and after what */
    private array $eventually = [];
    /** @var array<string, FunctionDef> what must hold of every step */
    private array $always = [];
    /** The functions of the file, when they and no class are checked. */
    private readonly ?ClassDef $functions;
    /** @var array<string, list<list<mixed>>> what to ask each invariant with */
    private array $questions = [];
    private ?FunctionDef $view = null;
    private ?Symmetry $symmetry = null;
    /** @var array<string, Refinement> */
    private array $refinements = [];
    /** @var array<string, bool> fair actions, and whether strongly */
    private array $fair = [];
    /** @var array<string, array{Type, int, string}> PHPDoc types that say more than PHP's, by property */
    private array $claims = [];
    /** @var list<string> */
    private array $skipped = [];

    /** @var array<int, Memory|null> null for one outside of the constraints that nothing needs any more */
    private array $states = [];
    private bool $needsGraph = false;
    /** @var array<string, int> */
    private array $numbers = [];
    /** @var list<array{?int, array<string, mixed>}> the state before each, and the call that led to it */
    private array $from = [];
    /** @var list<int> */
    private array $depths = [];
    /** @var list<bool> whether a state is inside every constraint */
    private array $isInside = [];
    /** @var array<string, array<int, array<int, array<string, mixed>>>> one call for each pair of states, by action */
    private array $moves = [];
    /** @var array{string, array{string, int}, array<string, mixed>}|null an exception that is a bug, where it was thrown, and the call */
    private ?array $failure = null;
    /** @var array<string, true> the actions that returned at least once */
    private array $finished = [];
    /** @var array<string, Promise> what the PHPDoc of the actions says that they return */
    private array $promises = [];
    /** @var array<string, string> what to say of each action that returned something else */
    private array $broken = [];
    /** @var array<string, true> the actions that changed something at least once */
    private array $changing = [];
    /** @var array<int, array<string, true>> the actions that returned, or changed something, in each state */
    private array $alive = [];
    private int $generated = 0;
    /** How many states the constraints cut off. */
    private int $outside = 0;

    /** @param (\Closure(string): void)|null $onProgress */
    public function __construct(
        private readonly string $file,
        ?string $className,
        private readonly bool $findStuck,
        private readonly int $maxStates,
        private readonly ?string $reason,
        private readonly ?\Closure $onProgress = null,
        private readonly bool $prefersRealCode = false,
        private readonly ?string $codeNote = null,
    ) {
        $program = new Program($file, $prefersRealCode);
        $this->choices = new Choices(new Plain());
        $this->interpreter = new Interpreter($program, $this->choices);
        $this->interpreter->destroysAtOnce = false;
        $this->domains = new Domains($this->interpreter);
        $this->interpreter->standIn = function (FunctionDef $method, Obj $object): mixed {
            $answers = $this->domains->getAnswers($method, $object);
            return $this->choices->pick($answers, array_map(fn (mixed $value) => "{$method->getLabel()} returns " . ($value === $object ? 'itself' : Memory::show($value, $this->interpreter)), $answers), $this->interpreter);
        };
        $this->functions = $className === null ? LooseFunctions::find($program, $file) : null;
        $this->domains->functions = $this->functions;
        $this->class = $this->functions ?? $this->choose($program, $className);
    }

    /**
     * Checks a class, with the real code of a framework where it is what is being
     * checked or where TLA-PHP's stand-in lacks something, and the stand-ins elsewhere.
     *
     * @template T
     * @param string|null $reason why there is no exact translation, null when nobody would expect one
     * @param (\Closure(string): void)|null $onProgress
     * @param \Closure(self): T $use
     * @return T
     */
    public static function check(string $file, ?string $className, bool $findStuck, int $maxStates, ?string $reason, ?\Closure $onProgress, \Closure $use): mixed
    {
        $make = static fn (bool $isReal, ?string $note = null) => new self($file, $className, $findStuck, $maxStates, $reason, $onProgress, $isReal, $note);
        $refusal = null;
        try {
            $checker = $make(false);
            $base = $checker->findReplaceable();
            if ($base === null) {
                return $use($checker);
            }
        } catch (PhpSourceError $error) {
            if ($error->standIn === null || (new Program($file))->getRealFile($error->standIn) === null) {
                throw $error;
            }
            return $use($make(true, "the stand-in for {$error->standIn} lacks something: {$error->reason}"));
        }
        try {
            return $use($make(true, $base === $checker->class ? 'its code is what is being checked' : "{$checker->class->shortName} is built on {$base->name}"));
        } catch (PhpSourceError $error) {
            $refusal = $error;
        }
        try {
            $place = basename($refusal->phpFile) . ":{$refusal->phpLine}";
            return $use($make(false, "WARNING: the real code of {$base->name} was not used, because of {$place}: {$refusal->reason}. A stand-in ran instead, which may do something else"));
        } catch (PhpSourceError) {
            throw $refusal;
        }
    }

    /** The class being checked when it belongs to a framework, or what it is built on, if its real code could run. */
    private function findReplaceable(): ?ClassDef
    {
        $program = $this->interpreter->program;
        if ($program->isFrameworkName($this->class->name)) {
            return $this->class;
        }
        for ($class = $this->class; $class !== null; $class = $class->parent) {
            foreach ([$class->name, ...$class->traits] as $name) {
                $found = $program->find($name);
                if ($found?->isStub === true && $program->isFrameworkName($found->name) && $program->getRealFile($found->name) !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /** @return list<string> whose code ran: the framework's or a stand-in */
    private function describeCode(): array
    {
        $program = $this->interpreter->program;
        $notes = [];
        if ($this->codeNote !== null && !$this->prefersRealCode) {
            $notes[] = $this->codeNote;
        }
        $replaced = $program->getReplaced();
        if ($this->prefersRealCode) {
            $notes[] = 'The real code of the framework ran where it is in the project and needs no scenario, because ' . $this->codeNote . ($replaced === [] ? '' : '. It ran instead of the stand-ins for ' . self::join($replaced));
        }
        $used = array_values(array_map(
            static fn (ClassDef $class) => $class->name . ' (' . basename($class->file) . ":{$class->node->getStartLine()}" . ($program->getRealFile($class->name) === null ? '' : '; the real one is in the project') . ')',
            array_filter($this->interpreter->standIns, static fn (ClassDef $class) => !$class->node instanceof Node\Stmt\Interface_),
        ));
        if ($used !== []) {
            $notes[] = 'Not the code of the framework, but a stand-in in stubs/ of TLA-PHP ran for ' . self::join($used) . '. What it leaves out was not checked';
        }
        return $notes;
    }

    /** @param list<string> $names */
    private static function join(array $names): string
    {
        return implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' and ' . (count($names) - 5) . ' more' : '');
    }

    private function choose(Program $program, ?string $wanted): ClassDef
    {
        $classes = [];
        foreach ($program->getClassNames($this->file) as $name) {
            if ($wanted !== null && strcasecmp(ltrim($wanted, '\\'), $name) !== 0 && !str_ends_with(strtolower($name), '\\' . strtolower(ltrim($wanted, '\\')))) {
                continue;
            }
            $class = $program->findIn($this->file, $name);
            if (!$class->isAbstract() && !$class->isEnum() && ($wanted !== null || !$class->isA('Throwable'))) {
                $classes[] = $class;
            }
        }
        if (count($classes) > 1) {
            $marked = array_values(array_filter($classes, fn (ClassDef $class) => array_filter($class->methods, fn (FunctionDef $method) => $this->getMarks($method) !== []) !== []));
            $classes = $marked === [] ? $classes : $marked;
        }
        return match (count($classes)) {
            0 => throw new PhpSourceError($wanted === null ? 'This file declares no class that can be made' : "This file does not declare the class {$wanted}, or it cannot be made", $this->file, 1),
            1 => $this->interpreter->need($classes[0]->name),
            default => throw new PhpSourceError('This file declares several classes; choose one with --class: ' . implode(', ', array_map(static fn (ClassDef $class) => $class->name, $classes)), $this->file, 1),
        };
    }

    /** @return array<string, array<int|string, mixed>> the attributes of TLA-PHP on a method, with their arguments */
    private function getMarks(FunctionDef $method): array
    {
        $marks = [];
        if ($method->node instanceof Node\Stmt\ClassMethod || $method->node instanceof Node\Stmt\Function_) {
            foreach ($method->node->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if (in_array($attribute->name->toString(), self::MARKS, true)) {
                        $marks[$attribute->name->toString()] = $this->interpreter->natives->readAttributes([new Node\AttributeGroup([$attribute])], $method->class ?? $this->functions)[0][1];
                    }
                }
            }
        }
        return $marks;
    }

    public function run(): ObjectReport
    {
        Budget::start();
        return $this->interpreter->guard(function (): ObjectReport {
            $this->readMembers();
            return $this->explore();
        });
    }

    /**
     * The methods that return something else than their PHPDoc says, for a class with an exact translation, which looks only at what they change.
     *
     * @return list<string> notes
     */
    public function findBrokenPromises(): array
    {
        $report = $this->run();
        return $this->broken === [] && $report->exitCode !== 0 ? ['What the methods return was compared with their PHPDoc only in the first ' . count($this->states) . ' states'] : array_values($this->broken);
    }

    private function readMembers(): void
    {
        foreach ($this->class->methods as $key => $method) {
            if ($method->class?->isStub === true || $method->body === null) {
                continue;
            }
            AttributeRules::needImport($method->node, $method->class?->name ?? $method->name, $method->file, fn (string $name) => $this->interpreter->program->find($name) !== null);
            $marks = $this->getMarks($method);
            if (isset($marks[Ignore::class])) {
                $why = $marks[Ignore::class]['reason'] ?? $marks[Ignore::class][0] ?? '';
                $this->skipped[] = "{$method->getLabel()} has #[Ignore]" . (is_string($why) && $why !== '' ? ": {$why}" : '');
                continue;
            }
            $isCheck = isset($marks[Invariant::class]) || isset($marks[Constraint::class]) || isset($marks[Eventually::class]) || isset($marks[View::class]) || isset($marks[Refines::class]);
            if (isset($marks[Always::class])) {
                if (count($method->params) !== 1 || $method->isStatic) {
                    throw new PhpSourceError("{$method->getLabel()} has #[Always], so it needs one parameter: " . ($this->functions === null ? 'the object before the step' : 'an array with the global variables before the step'), $method->file, $method->getLine());
                }
                $this->always[$key] = $method;
                continue;
            }
            if ($isCheck && $method->params !== [] && !isset($marks[Invariant::class])) {
                throw new PhpSourceError("{$method->getLabel()} is asked in a state, so it cannot have parameters", $method->file, $method->getLine());
            }
            if (isset($marks[Invariant::class])) {
                $this->invariants[$key] = $method;
                $this->questions[$key] = $method->params === [] ? [[]] : $this->getArguments($method);
            }
            if (isset($marks[Constraint::class])) {
                $this->constraints[$key] = $method;
            }
            if (isset($marks[Eventually::class])) {
                $after = $marks[Eventually::class]['after'] ?? $marks[Eventually::class][0] ?? null;
                $target = is_string($after) ? $this->class->getMethod($after) : null;
                if ($after !== null && $target === null) {
                    throw new PhpSourceError('#[Eventually] needs the name of a method of this class in `after`', $method->file, $method->getLine());
                }
                $this->eventually[$key] = [$method, $target];
            }
            if (isset($marks[View::class])) {
                if ($this->view !== null) {
                    throw new PhpSourceError('Only one method can have #[View]', $method->file, $method->getLine());
                }
                $this->view = $method;
            }
            if (isset($marks[Refines::class])) {
                $this->refinements[$key] = Refinement::read($method, $marks[Refines::class]);
            }
            // Of the magic methods only __invoke() is called by name from outside.
            if ($isCheck || $method->visibility !== 'public' || (str_starts_with($key, '__') && $key !== '__invoke')) {
                if ($key === '__call') {
                    $this->skipped[] = "{$method->getLabel()} answers to names that are not known";
                }
                continue;
            }
            if ($method->isStatic) {
                if (!$this->isFactory($method)) {
                    $this->skipped[] = "{$method->getLabel()} is static";
                }
                continue;
            }
            $this->actions[$key] = $method;
            if (isset($marks[Fair::class])) {
                $this->fair[$key] = ($marks[Fair::class]['strong'] ?? $marks[Fair::class][0] ?? false) === true;
            }
        }
        foreach ($this->class->properties as $name => $property) {
            $doc = DocTypeParser::findTag($property->doc, 'var');
            $constructor = $this->class->getMethod('__construct');
            $doc ??= $property->class === $constructor?->class ? DocTypeParser::findTag($constructor?->node->getDocComment()?->getText(), 'param', $name) : null;
            $type = $doc === null || $property->isStatic ? null : DocTypeParser::parse($doc, static fn () => null);
            if ($type !== null && self::saysMore($type)) {
                $this->claims[$name] = [$type, $property->line, $property->class->file ?? $this->file];
            }
        }
        $this->symmetry = Symmetry::find($this->findNamedClasses(), $this->interpreter);
        $future = $this->eventually !== [] ? $this->eventually[array_key_first($this->eventually)][0] : ($this->refinements === [] ? null : $this->refinements[array_key_first($this->refinements)]->method);
        if ($future !== null && ($this->view !== null || $this->symmetry !== null)) {
            throw new PhpSourceError("{$future->getLabel()} is about whole executions, so it needs every state, and " . ($this->view !== null ? '#[View]' : '#[Symmetric]') . ' leaves some out. Check them in two classes, or in two runs', $future->file, $future->getLine());
        }
        // Everything that has no values is told at once.
        $errors = $pure = $inherited = $helpers = [];
        foreach ($this->getWays() as $way) {
            try {
                $this->getArguments($way);
            } catch (TranslationFailure $failure) {
                array_push($errors, ...$failure->errors);
            }
        }
        foreach ($this->actions as $key => $method) {
            try {
                $this->arguments[$key] = $this->getArguments($method);
            } catch (TranslationFailure $failure) {
                if ($method->class !== $this->class && in_array($method->class?->name, $this->interpreter->program->getReplaced(), true)) {
                    // A stand-in's methods are not called at all.
                    $inherited[$key] = "{$method->name}()";
                } elseif ($this->functions !== null && $this->invariants !== []) {
                    // It is there for the others, which call it.
                    $helpers[$key] = "{$method->name}()";
                } elseif ($this->isPure($method)) {
                    $pure[$key] = $failure;
                } else {
                    array_push($errors, ...$failure->errors);
                }
            }
        }
        foreach ($pure as $key => $failure) {
            // Something has to be left to check.
            if (count($pure) === count($this->actions)) {
                array_push($errors, ...$failure->errors);
                continue;
            }
            $this->skipped[] = "{$this->actions[$key]->getLabel()} changes nothing, and was not called for lack of values: {$failure->errors[0]->reason}";
        }
        if ($inherited !== []) {
            $this->skipped[] = self::join(array_values($inherited)) . ', which ' . (count($inherited) === 1 ? 'is' : 'are') . " inherited from the framework, for lack of values. Declare one in {$this->class->shortName}, with #[Values], to have it called";
        }
        if ($helpers !== []) {
            $this->skipped[] = self::join(array_values($helpers)) . ': only called by the other functions, for lack of values';
        }
        $this->actions = array_diff_key($this->actions, $pure, $inherited, $helpers);
        $this->promises = array_filter(array_map(static fn (FunctionDef $method) => Promise::read($method->node), $this->actions));
        if ($errors !== []) {
            throw new TranslationFailure($errors);
        }
    }

    /** @return list<ClassDef> the classes that the file names */
    private function findNamedClasses(): array
    {
        $classes = [];
        $program = $this->interpreter->program;
        foreach ((new NodeFinder())->findInstanceOf([...$program->getIncluded($this->class->file)[0], ...$program->getIncluded($this->file)[0]], Node\Name::class) as $name) {
            $class = $name->isSpecialClassName() || isset($classes[$name->toString()]) ? null : $program->find($name->toString());
            if ($class !== null) {
                $classes[$name->toString()] = $class;
            }
        }
        foreach ($program->getClassNames($this->file) as $name) {
            $classes[$name] ??= $program->find($name);
        }
        return array_values(array_filter($classes));
    }

    /**
     * Whether it is plain that a method changes nothing: it only reads, computes, and
     * calls others of the class for which the same is plain.
     *
     * @param list<string> $callers
     */
    private function isPure(FunctionDef $method, array $callers = []): bool
    {
        if ($method->body === null || in_array($method->name, $callers, true) || $method->byRef) {
            return false;
        }
        $isUnsafe = function (Node $node) use ($method, $callers): bool {
            if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp) {
                return !$node->var instanceof Node\Expr\Variable;
            }
            if ($node instanceof Node\Expr\MethodCall) {
                $target = $node->var instanceof Node\Expr\Variable && $node->var->name === 'this' && $node->name instanceof Node\Identifier ? $this->class->getMethod($node->name->toString()) : null;
                return $target === null || !$this->isPure($target, [...$callers, $method->name]);
            }
            if ($node instanceof Node\Expr\FuncCall) {
                return !$node->name instanceof Node\Name || !in_array($node->name->toLowerString(), self::PURE_FUNCTIONS, true);
            }
            if ($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\ArrayDimFetch) {
                // Reading may run code: __get(), a hook, or offsetGet() of an object.
                for ($root = $node; $root instanceof Node\Expr\ArrayDimFetch; $root = $root->var) {
                }
                $property = $root instanceof Node\Expr\PropertyFetch && $root->var instanceof Node\Expr\Variable && $root->var->name === 'this' && $root->name instanceof Node\Identifier
                    ? $this->class->properties[$root->name->toString()] ?? null : null;
                $type = $property?->type instanceof Node\NullableType ? $property->type->type : $property?->type;
                return $property === null || $property->hooks !== [] || ($root !== $node && !($type instanceof Node\Identifier && $type->toLowerString() === 'array'));
            }
            return !($node instanceof Node\Stmt\Return_ || $node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_ || $node instanceof Node\Stmt\Expression
                || ($node instanceof Node\Stmt\Foreach_ && !$node->byRef && $node->valueVar instanceof Node\Expr\Variable)
                || $node instanceof Node\Expr\BinaryOp || $node instanceof Node\Expr\BooleanNot || $node instanceof Node\Expr\UnaryMinus || $node instanceof Node\Expr\Variable
                || $node instanceof Node\Expr\StaticPropertyFetch || $node instanceof Node\Expr\ClassConstFetch || $node instanceof Node\Expr\ConstFetch
                || $node instanceof Node\Expr\Array_ || $node instanceof Node\Expr\Ternary || $node instanceof Node\Expr\Match_ || $node instanceof Node\Expr\Isset_ || $node instanceof Node\Expr\Empty_ || $node instanceof Node\Expr\Instanceof_
                || $node instanceof Node\Expr\Cast\Int_ || $node instanceof Node\Expr\Cast\Bool_ || $node instanceof Node\Scalar || $node instanceof Node\Identifier || $node instanceof Node\Name || $node instanceof Node\Arg || $node instanceof Node\ArrayItem || $node instanceof Node\MatchArm || $node instanceof Node\InterpolatedStringPart);
        };
        return (new NodeFinder())->findFirst($method->body, $isUnsafe) === null;
    }

    /** @return list<list<mixed>> */
    private function getArguments(FunctionDef $method): array
    {
        // Objects among them are made once, so they cannot be made in several ways.
        return $this->choices->close(fn () => $this->domains->getArguments($method));
    }

    /** @return list<FunctionDef> the constructor, or the static methods that call it when it is not public */
    private function getWays(): array
    {
        $constructor = $this->class->getMethod('__construct');
        if ($constructor === null || $constructor->visibility === 'public') {
            return array_values(array_filter([$constructor]));
        }
        return array_values(array_filter($this->class->methods, fn (FunctionDef $method) => $method->isStatic && $method->visibility === 'public' && $this->isFactory($method)));
    }

    /** Whether a static method makes objects of a class whose constructor is not public. */
    private function isFactory(FunctionDef $method): bool
    {
        $type = $method->returnType instanceof Node\NullableType ? $method->returnType->type : $method->returnType;
        return ($this->class->getMethod('__construct')->visibility ?? 'public') !== 'public'
            && $type instanceof Node\Name && ($type->isSpecialClassName() || strcasecmp($type->toString(), $this->class->name) === 0);
    }

    private static function saysMore(Type $type): bool
    {
        return $type->min !== null || $type->max !== null || $type->values !== null || $type->nonEmpty
            || ($type->isArray() && (($type->key !== null && self::saysMore($type->key)) || ($type->value !== null && self::saysMore($type->value)) || $type->kind === Kind::List));
    }

    private static function fits(mixed $value, Type $type): bool
    {
        if ($value === null) {
            return $type->nullable;
        }
        if ($type->values !== null && !in_array($value, $type->values, true)) {
            return false;
        }
        if (is_int($value)) {
            return $type->kind !== Kind::Int || (($type->min === null || $value >= $type->min) && ($type->max === null || $value <= $type->max));
        }
        if (!is_array($value)) {
            return !$type->nonEmpty || $value !== '';
        }
        if (($type->nonEmpty && $value === []) || ($type->kind === Kind::List && !array_is_list($value))) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (($type->key !== null && !self::fits($key, $type->key)) || ($type->value !== null && !self::fits($item, $type->value))) {
                return false;
            }
        }
        return true;
    }

    // The search

    /** @param list<mixed> $arguments */
    private function call(FunctionDef $method, array $arguments, ?Obj $object): mixed
    {
        return $this->functions === null || $object === null ? $this->interpreter->call($method, $arguments, $object, $this->class)
            : LooseFunctions::with($object, $method, $this->interpreter, fn () => $this->interpreter->call($method, $arguments));
    }

    /**
     * Calls a method and describes the call.
     *
     * @param list<mixed> $arguments
     * @return array{?Obj, array<string, mixed>, bool} the object that a constructor or factory made, the call, and whether it threw
     */
    private function perform(FunctionDef $method, array $arguments, ?Obj $object): array
    {
        $isNew = $object === null;
        $names = [];
        foreach ($method->params as $index => $param) {
            if (array_key_exists($index, $arguments) && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $names[$param->var->name] = $arguments[$index];
            }
        }
        $shown = [];
        foreach ($names as $name => $value) {
            $shown[] = "{$name}: " . Memory::show($value, $this->interpreter);
        }
        $label = $isNew ? ($method->isStatic ? "{$this->class->shortName}::{$method->name}" : "new {$this->class->shortName}") : $method->name;
        $call = [
            'call' => [
                'method' => $method->name,
                'arguments' => (object) array_map(fn (mixed $value) => Memory::toJson($value, $this->interpreter), $names),
                'file' => $method->file,
                'line' => $method->getLine(),
            ],
            'code' => "{$label}(" . implode(', ', $shown) . ')',
            'result' => '',
        ];
        $this->pending = $call;
        $this->interpreter->home = [$method->file, $method->getLine()];
        // The call may change the objects it is given; they are made again for the next one.
        $holder = Copier::copy(new Obj('stdClass', ['all' => $arguments]), $this->interpreter);
        try {
            if ($isNew && !$method->isStatic) {
                $object = $this->interpreter->instantiate($this->class, $holder->props['all']);
                return [$object, $this->tellChoices($call), false];
            }
            $this->interpreter->returnLine = null;
            $result = $this->call($method, $holder->props['all'], $object);
            if ($isNew) {
                return $result instanceof Obj ? [$result, $this->tellChoices($call), false] : [null, $call, true];
            }
            if ($result instanceof Lambda) {
                $this->interpreter->notes["{$method->getLabel()} returns a closure, which is not called: what it would do is not in the model"] = true;
            }
            $key = strtolower($method->name);
            $promise = $this->promises[$key] ?? null;
            if ($promise !== null && !isset($this->broken[$key]) && !$promise->isKept($result)) {
                $this->broken[$key] = "WARNING: {$method->getLabel()} returned " . Memory::show($result, $this->interpreter) . ', and its PHPDoc in ' . basename($method->file) . ":{$method->getLine()} says {$promise}";
            }
            $returns = $method->returnType instanceof Node\Identifier ? $method->returnType->toLowerString() : null;
            if (!in_array($returns, ['void', 'never'], true) && !($returns === null && $method->returnType === null && $result === null)) {
                $call['result'] = $result === $object ? 'returned $this' : 'returned ' . Memory::show($result, $this->interpreter);
                $call['result'] .= $this->interpreter->returnLine === null ? '' : " at line {$this->interpreter->returnLine}";
                $call['call']['returned'] = $result === $object ? '$this' : Memory::toJson($result, $this->interpreter);
                $call['call']['returnedAtLine'] = $this->interpreter->returnLine;
            }
            return [$object, $this->tellChoices($call), false];
        } catch (Thrown $thrown) {
            $error = $thrown->object;
            $call['result'] = "threw {$error->class} at line {$error->props['line']}";
            $call['call']['threw'] = ['class' => $error->class, 'message' => $error->props['message'] ?? '', 'file' => $error->props['file'], 'line' => $error->props['line']];
            $class = $this->interpreter->classOf($error);
            $throws = Throws::read($method->node->getDocComment()?->getText(), fn (string $name) => $this->interpreter->program->resolveName($name, $method->file));
            $why = $throws->judge(static fn (string $name) => $class->isA($name));
            if ($why !== null) {
                $message = (string) ($error->props['message'] ?? '');
                $this->failure = ["{$method->getLabel()} throws {$error->class}" . ($message === '' ? '' : ": {$message}") . $why, [(string) $error->props['file'], (int) $error->props['line']], $this->tellChoices($call)];
            }
            return [$object, $this->tellChoices($call), true];
        } catch (Exited) {
            throw $this->interpreter->unsupported('exit is not modelled');
        }
    }

    /**
     * @param array<string, mixed> $call
     * @return array<string, mixed>
     */
    private function tellChoices(array $call): array
    {
        $taken = $this->choices->getTaken();
        if ($taken !== []) {
            $call['call']['choices'] = $taken;
            $call['result'] = ltrim("{$call['result']} when " . implode(' and ', array_map(static fn (string $choice) => "it {$choice}", $taken)));
            $call['result'] = (string) preg_replace('~\bit (?=\S+\(\) returns )~', '', $call['result']);
        }
        return $call;
    }

    /** @var array<string, mixed>|null the call in progress, for a report of one that cannot go on */
    private ?array $pending = null;

    private function explore(): ObjectReport
    {
        $at = null;
        try {
            $problem = $this->start();
            for ($at = 0; $problem === null && $at < count($this->states); $at++) {
                if ($this->onProgress !== null && $at > 0 && $at % 5000 === 0) {
                    ($this->onProgress)("{$at} states looked at, " . (count($this->states) - $at) . ' waiting');
                    if ($at === 5000 && $this->constraints === [] && ($growth = $this->findGrowth()) !== '') {
                        ($this->onProgress)('Without a #[Constraint] this may never end' . $growth);
                    }
                }
                $inside = count($this->states) - $this->outside;
                if ($inside > $this->maxStates) {
                    return $this->report('incomplete', 2, "Not finished: there are more than {$this->maxStates} states" . ($this->constraints === [] ? '. Bound them with #[Constraint] or smaller ranges' : ' inside the #[Constraint]. Make it or the ranges smaller') . ', or raise --max-states' . $this->findGrowth(), null, null, $this->getTemporalLabels());
                }
                if (Budget::isSpent()) {
                    return $this->report('incomplete', 2, 'Not finished: ' . Budget::describe($inside) . '. ' . ($this->constraints === [] ? 'Bound them with #[Constraint] or smaller ranges' : 'Make the #[Constraint] or the ranges smaller') . ', or raise ' . Budget::getOption() . $this->findGrowth(), null, null, $this->getTemporalLabels());
                }
                // They are checked and go no further, but each takes memory.
                if ($this->outside > self::OUTSIDE * $this->maxStates) {
                    return $this->report('incomplete', 2, 'Not finished: beside ' . $inside . ' states inside the #[Constraint], more than ' . self::OUTSIDE * $this->maxStates . ' are just outside of it, one call away. A smaller #[Constraint] does not help much with these: give the parameters fewer values, or raise --max-states', null, null, $this->getTemporalLabels());
                }
                $problem = $this->isInside[$at] ? $this->visit($at) : null;
            }
        } catch (Halt $halt) {
            $steps = $at === null ? [] : $this->trace($at);
            return $this->report('error', 14, "Cannot go on: {$halt->reason}", [$halt->phpFile, $halt->phpLine], null, $this->getTemporalLabels(), $steps, $this->pending);
        }
        if ($problem !== null) {
            return $problem;
        }
        if ($this->states === []) {
            return $this->report('error', 255, 'The constructor throws with every argument it was given, so there is no object to check', [$this->class->file, $this->class->getMethod('__construct')?->getLine() ?? $this->class->node->getStartLine()], null, []);
        }
        if ($this->findStuck && $this->moves !== []) {
            foreach (array_keys($this->states) as $state) {
                if ($this->isInside[$state] && array_intersect_key($this->alive[$state] ?? [], $this->moves) === []) {
                    return $this->report('stuck', 11, 'Stuck: after the last step, every method that could change the object throws', null, null, $this->getTemporalLabels(), $this->trace($state));
                }
            }
        }
        return $this->eventually === [] && $this->refinements === [] ? $this->report('ok', 0, null, null, null, []) : $this->checkTemporal();
    }

    /** Runs what the file does outside of its functions, which makes the global variables. */
    private function startFunctions(ClassDef $functions): ?ObjectReport
    {
        $problem = null;
        $line = $functions->node->getStartLine();
        $this->choices->runEach(function () use ($functions, $line, &$problem): bool {
            $this->interpreter->reset();
            $call = ['call' => ['method' => 'include', 'arguments' => (object) [], 'file' => $functions->file, 'line' => 1], 'code' => 'include ' . basename($functions->file), 'result' => ''];
            $this->pending = $call;
            $this->interpreter->home = [$functions->file, $line];
            $object = new Obj($functions->name);
            try {
                LooseFunctions::with($object, $functions->methods[array_key_first($functions->methods)], $this->interpreter, fn (Scope $scope) => $this->interpreter->includeFile($functions->file, $scope));
            } catch (Thrown $thrown) {
                $error = $thrown->object;
                $this->failure = ["The code outside of the functions throws {$error->class}: " . ($error->props['message'] ?? ''), [(string) $error->props['file'], (int) $error->props['line']], $this->tellChoices($call)];
            } catch (Exited) {
                throw $this->interpreter->unsupported('exit is not modelled');
            }
            $this->generated++;
            $problem = $this->failure !== null ? $this->reportFailure(null) : $this->arrive($object, null, $this->tellChoices($call), '');
            return $problem === null;
        }, $this->interpreter);
        return $problem;
    }

    private function start(): ?ObjectReport
    {
        if ($this->functions !== null) {
            return $this->startFunctions($this->functions);
        }
        $constructor = $this->class->getMethod('__construct');
        if ($constructor === null) {
            $this->interpreter->reset();
            $call = ['call' => ['method' => '__construct', 'arguments' => (object) [], 'file' => $this->class->file, 'line' => $this->class->node->getStartLine()], 'code' => "new {$this->class->shortName}()", 'result' => ''];
            return $this->arrive($this->interpreter->instantiate($this->class, []), null, $call, '');
        }
        $ways = $this->getWays();
        if ($ways === []) {
            throw new PhpSourceError('The constructor is not public, and no public static method returns self', $constructor->file, $constructor->getLine());
        }
        foreach ($ways as $way) {
            foreach ($this->getArguments($way) as $arguments) {
                $problem = null;
                $this->choices->runEach(function () use ($way, $arguments, &$problem): bool {
                    $this->interpreter->reset();
                    [$object, $call, $isThrown] = $this->perform($way, $arguments, null);
                    $this->generated++;
                    $problem = $this->failure !== null ? $this->reportFailure(null) : ($isThrown || $object === null ? null : $this->arrive($object, null, $call, ''));
                    return $problem === null;
                }, $this->interpreter);
                if ($problem !== null) {
                    return $problem;
                }
            }
        }
        return null;
    }

    /** @param int|null $at the state in which the call was made */
    private function reportFailure(?int $at): ObjectReport
    {
        [$problem, $place, $call] = $this->failure ?? throw new \LogicException('Nothing failed');
        return $this->report('error', 14, $problem, $place, null, $this->getTemporalLabels(), $at === null ? [] : $this->trace($at), $call);
    }

    private function visit(int $at): ?ObjectReport
    {
        foreach ($this->actions as $key => $method) {
            foreach ($this->arguments[$key] as $arguments) {
                $problem = null;
                $this->choices->runEach(function () use ($at, $key, $method, $arguments, &$problem): bool {
                    $object = $this->states[$at]->restore($this->interpreter);
                    [, $call, $isThrown] = $this->perform($method, $arguments, $object);
                    $this->generated++;
                    if ($this->failure !== null) {
                        $problem = $this->reportFailure($at);
                        return false;
                    }
                    if (!$isThrown) {
                        $this->finished[$key] = $this->alive[$at][$key] = true;
                    }
                    $problem = $this->arrive($object, $at, $call, $key);
                    return $problem === null;
                }, $this->interpreter);
                if ($problem !== null) {
                    return $problem;
                }
            }
        }
        return null;
    }

    /**
     * Records a state, and checks it if it is new.
     *
     * @param array<string, mixed> $call
     */
    private function arrive(Obj $object, ?int $before, array $call, string $action): ?ObjectReport
    {
        $memory = Memory::take($object, $this->interpreter);
        if ($before !== null && $this->always !== []) {
            $problem = $this->judgeStep($before, $memory, $call);
            if ($problem !== null) {
                return $problem;
            }
        }
        $key = $this->view === null ? $memory->getKey($this->interpreter, symmetry: $this->symmetry) : Memory::hash($this->askIn($this->view, $memory), $this->interpreter, symmetry: $this->symmetry);
        $isNew = !isset($this->numbers[$key]);
        $number = $this->numbers[$key] ??= count($this->states);
        if ($before !== null && $number !== $before) {
            $this->moves[$action][$before][$number] ??= $call;
            $this->alive[$before][$action] = $this->changing[$action] = true;
        }
        if (!$isNew) {
            return null;
        }
        $this->states[] = $memory;
        $this->from[] = [$before, $call];
        $this->depths[] = $before === null ? 1 : $this->depths[$before] + 1;
        $this->pending = $call;
        foreach ($this->claims as $name => [$type, $line, $file]) {
            $props = $memory->getObject()->props;
            if (array_key_exists($name, $props) && !self::fits($props[$name], $type)) {
                $check = ['name' => "the PHPDoc type of {$this->class->shortName}::\${$name}, {$type}", 'file' => $file, 'line' => $line];
                return $this->report('violation', 12, "Invariant violated: {$check['name']}", [$file, $line], $check, $this->getTemporalLabels(), $this->trace($number));
            }
        }
        foreach ($this->invariants as $method) {
            $wrong = $this->findWrong($method, $memory);
            if ($wrong !== null) {
                return $this->report('violation', 12, "Invariant violated: {$wrong}", [$method->file, $method->getLine()], self::describe($method), $this->getTemporalLabels(), $this->trace($number), alsoViolated: $this->findViolated($number, $method));
            }
        }
        $isInside = true;
        foreach ($this->constraints as $method) {
            $isInside = $isInside && $this->ask($method, $number);
        }
        $this->isInside[$number] = $isInside;
        if (!$isInside) {
            $this->outside++;
            // Nothing starts from it, so only a graph needs it.
            $this->states[$number] = $this->needsGraph || $this->eventually !== [] || $this->refinements !== [] ? $memory : null;
        }
        return null;
    }

    /** @return list<array{name: string, file: string, line: int}> the other invariants that a state violates */
    private function findViolated(int $state, FunctionDef $known): array
    {
        $violated = [];
        foreach ($this->invariants as $method) {
            try {
                if ($method !== $known && $this->findWrong($method, $this->states[$state] ?? throw new \LogicException('The state was dropped')) !== null) {
                    $violated[] = self::describe($method);
                }
            } catch (Halt) {
                // It says nothing about this state.
            }
        }
        return $violated;
    }

    /** A property that is larger the more calls are made, for a search that did not end. */
    private function findGrowth(): string
    {
        $most = [];
        foreach ($this->states as $number => $memory) {
            foreach ($memory?->getObject()->props ?? [] as $name => $value) {
                if (is_int($value) || is_float($value) || is_array($value)) {
                    $depth = $this->depths[$number];
                    $most[$name][$depth] = max($most[$name][$depth] ?? 0, is_array($value) ? count($value) : abs($value));
                }
            }
        }
        foreach ($most as $name => $sizes) {
            ksort($sizes);
            $last = array_slice($sizes, -6);
            $isGrowing = count($last) === 6;
            for ($at = 1; $at < count($last); $at++) {
                $isGrowing = $isGrowing && $last[$at] > $last[$at - 1];
            }
            if ($isGrowing) {
                return ". \${$name} grows with every call";
            }
        }
        return '';
    }

    /**
     * Checks the rules about steps, for one that changes something.
     *
     * @param array<string, mixed> $call
     */
    private function judgeStep(int $before, Memory $after, array $call): ?ObjectReport
    {
        $old = $this->states[$before] ?? throw new \LogicException('No call is made from a state that was dropped');
        if ($old->getKey($this->interpreter) === $after->getKey($this->interpreter)) {
            return null;
        }
        foreach ($this->always as $method) {
            if (!$this->toBool($this->askIn($method, $after, $old), $method)) {
                $steps = [...$this->trace($before), $call + ['state' => $this->readState($after)]];
                return $this->report('violation', 13, "Broken by the last step: {$method->getLabel()}", [$method->file, $method->getLine()], self::describe($method), $this->getTemporalLabels(), $steps);
            }
        }
        return null;
    }

    /** The call of an invariant that returns false in a state, if any does. */
    private function findWrong(FunctionDef $method, Memory $memory): ?string
    {
        foreach ($this->questions[array_search($method, $this->invariants, true)] as $arguments) {
            if (!$this->toBool($this->askIn($method, $memory, arguments: $arguments), $method)) {
                return $method->params === [] ? $method->getLabel()
                    : substr($method->getLabel(), 0, -1) . implode(', ', array_map(fn (mixed $value) => Memory::show($value, $this->interpreter), $arguments)) . ')';
            }
        }
        return null;
    }

    /** What a boolean method says in a state. */
    private function ask(FunctionDef $method, int $state): bool
    {
        return $this->toBool($this->askIn($method, $this->states[$state] ?? throw new \LogicException('The state was dropped')), $method);
    }

    private function toBool(mixed $answer, FunctionDef $method): bool
    {
        return is_bool($answer) ? $answer : throw new PhpSourceError("{$method->getLabel()} must return a boolean", $method->file, $method->getLine());
    }

    /**
     * What a method that must change nothing answers in a state, given the object as it was before when it asks for it.
     *
     * @param list<mixed> $arguments
     */
    private function askIn(FunctionDef $method, Memory $memory, ?Memory $before = null, array $arguments = []): mixed
    {
        $object = $memory->restore($this->interpreter);
        $arguments = $before === null ? Copier::copy(new Obj('stdClass', ['all' => $arguments]), $this->interpreter)->props['all'] : [$this->functions === null ? $before->copy($this->interpreter) : $before->copy($this->interpreter)->props];
        try {
            $answer = $this->choices->close(fn () => $this->call($method, $arguments, $object));
        } catch (Thrown $thrown) {
            throw new Halt("{$method->getLabel()} throws {$thrown->object->class}: " . ($thrown->object->props['message'] ?? ''), (string) $thrown->object->props['file'], (int) $thrown->object->props['line']);
        }
        if (Memory::take($object, $this->interpreter)->getKey($this->interpreter, false) !== $memory->getKey($this->interpreter, false)) {
            throw new PhpSourceError("{$method->getLabel()} changes " . ($this->functions === null ? 'the object' : 'a global or static variable') . ", so checking it would change the result", $method->file, $method->getLine());
        }
        return $answer;
    }

    // Temporal properties

    /**
     * The graph of states as a TLA+ module.
     *
     * @return array{string, string, array<string, string>, array<string, string>} module, configuration, action by operator, property by operator
     */
    private function writeGraph(bool $withInvariants): array
    {
        $module = $this->functions === null ? $this->class->shortName : self::identify(basename($this->class->file, '.php'));
        $text = ['\* Generated by `tla php` from ' . basename($this->class->file) . ": the states that its code reaches.\nEXTENDS " . ($this->refinements === [] ? 'Naturals' : 'Naturals, TLC'), 'VARIABLE state'];
        $comments = [];
        $numbers = [];
        foreach ($this->states as $number => $memory) {
            if ($this->isInside[$number]) {
                $numbers[$number] = count($numbers) + 1;
                $comments[] = "\\* {$numbers[$number]}: " . str_replace(["\n", "\r"], ' ', $this->showState($memory));
            }
        }
        $set = static fn (array $states): string => '{' . implode(', ', array_map(static fn (int $state) => $numbers[$state], array_filter($states, static fn (int $state) => isset($numbers[$state])))) . '}';
        $text[] = implode("\n", $comments);
        $text[] = 'Init == state \in ' . $set(array_keys(array_filter($this->from, static fn (array $from) => $from[0] === null)));
        $actions = [];
        $next = [];
        $fairness = '';
        foreach ($this->moves as $key => $moves) {
            $name = 'call_' . self::identify($this->actions[$key]->name);
            $actions[$name] = $key;
            $targets = [];
            foreach (array_keys($numbers) as $state) {
                $targets[] = $set(array_keys($moves[$state] ?? []));
            }
            $text[] = "\\* {$this->actions[$key]->getLabel()}\n{$name} == state' \\in <<" . implode(', ', $targets) . '>>[state]';
            $next[] = $name;
            if (isset($this->fair[$key])) {
                $fairness .= ' /\\ ' . ($this->fair[$key] ? 'SF' : 'WF') . "_state({$name})";
            }
        }
        foreach (array_diff_key($this->fair, $this->moves) as $key => $_) {
            $this->interpreter->notes["{$this->actions[$key]->getLabel()} changes nothing, so #[Fair] has no meaning on it"] = true;
        }
        $text[] = $next === [] ? 'Next == UNCHANGED state' : 'Next == ' . implode(' \/ ', $next);
        $text[] = "Spec == Init /\\ [][Next]_state{$fairness}";
        $config = ['\* Generated by `tla php`', 'SPECIFICATION Spec', 'CHECK_DEADLOCK FALSE'];
        $where = fn (FunctionDef $method) => 'state \in ' . $set(array_values(array_filter(array_keys($numbers), fn (int $state) => $this->ask($method, $state))));
        foreach ($withInvariants ? $this->invariants : [] as $method) {
            $name = 'holds_' . self::identify($method->name);
            $text[] = "{$name} == state \\in " . $set(array_values(array_filter(array_keys($numbers), fn (int $state) => $this->findWrong($method, $this->states[$state] ?? throw new \LogicException('The state was dropped')) === null)));
            $config[] = "INVARIANT {$name}";
        }
        $properties = [];
        foreach ($this->eventually as $key => [$method, $after]) {
            $name = self::identify($method->name);
            $text[] = "reached_{$name} == {$where($method)}";
            if ($after !== null) {
                $text[] = "before_{$name} == {$where($after)}";
            }
            $text[] = "eventually_{$name} == " . ($after === null ? "<>reached_{$name}" : "before_{$name} ~> reached_{$name}");
            $config[] = "PROPERTY eventually_{$name}";
            $properties["eventually_{$name}"] = $key;
        }
        $constants = [];
        $isNull = false;
        foreach ($this->refinements as $key => $refinement) {
            $name = self::identify($refinement->method->name);
            $with = [];
            $values = [];
            foreach (array_keys($numbers) as $state) {
                $memory = $this->states[$state] ?? throw new \LogicException('The state was dropped');
                foreach ($refinement->translate($this->askIn($refinement->method, $memory), $this->interpreter) as $variable => $value) {
                    $values[$variable][] = $value;
                    $isNull = $isNull || preg_match('/\bnull\b/', $value) === 1;
                }
            }
            foreach ($values as $variable => $texts) {
                $text[] = "{$name}_{$variable} == <<" . implode(', ', $texts) . '>>[state]';
                $with[] = "{$variable} <- {$name}_{$variable}";
            }
            $constants += $refinement->constants;
            $text[] = "\\* {$refinement->method->getLabel()}\n{$name}_as == INSTANCE {$refinement->module}" . ($with === [] ? '' : ' WITH ' . implode(', ', $with));
            $text[] = "refines_{$name} == {$name}_as!{$refinement->specification}";
            $config[] = "PROPERTY refines_{$name}";
            $properties["refines_{$name}"] = $key;
        }
        if ($isNull) {
            $constants['null'] ??= 'null';
        }
        if ($constants !== []) {
            array_splice($text, 1, 0, ['CONSTANTS ' . implode(', ', array_keys($constants))]);
            foreach ($constants as $name => $value) {
                $config[] = "CONSTANT {$name} = {$value}";
            }
        }
        if (in_array($module, array_map(static fn (Refinement $refinement) => $refinement->module, $this->refinements), true)) {
            $module .= '_states';
        }
        return ["---- MODULE {$module} ----\n" . implode("\n\n", $text) . "\n\n====\n", implode("\n", $config) . "\n", $actions, $properties];
    }

    /** A name for TLA+, which has no backslashes. */
    private static function identify(string $name): string
    {
        return (string) preg_replace('/\W/', '_', $name);
    }

    private function checkTemporal(): ObjectReport
    {
        [$module, $config, $actions, $properties] = $this->writeGraph(false);
        $output = new CheckerOutput();
        $model = new Model(Parser::parseModule($module, 'graph.tla'), ConfigParser::parse($config, 'graph.cfg'), array_values(array_unique(array_map(static fn (Refinement $refinement) => $refinement->directory, $this->refinements))), $output->add(...));
        $result = (new ModelChecker($model, $output->add(...), false, 1))->run();
        if ($result->exitCode === 0) {
            return $this->report('ok', 0, null, null, null, []);
        }
        $error = implode("\n", $output->errors);
        if (preg_match('/^(?:Temporal property|Property|Action property) (\w+) (?:is|was) violated/m', $error, $match) !== 1 || !isset($properties[$match[1]])) {
            throw new \LogicException("The graph of states could not be checked: {$error}");
        }
        $inside = array_keys(array_filter($this->isInside));
        $path = array_map(static fn (array $state) => $inside[(int) $state[1]['state'] - 1], $output->states);
        $steps = [];
        foreach ($path as $index => $state) {
            $call = $index === 0 ? $this->from[$state][1] : $this->findCall($path[$index - 1], $state);
            $steps[] = $call + ['state' => $this->readState($this->states[$state])];
        }
        $loop = null;
        if ($output->loopLabel !== null && $output->loopsTo !== null && $path !== []) {
            $loop = $this->findCall($path[count($path) - 1], $path[$output->loopsTo - 1]);
        }
        $key = $properties[$match[1]];
        $method = $this->eventually[$key][0] ?? $this->refinements[$key]->method;
        return $this->report('violation', $result->exitCode, (isset($this->eventually[$key]) ? 'Temporal property violated: ' : 'Not allowed by the specification: ') . $this->labelOf($key), [$method->file, $method->getLine()], self::describe($method, $this->labelOf($key)), [], $steps, null, $output->loopsTo, $loop);
    }

    /** @return array<string, mixed> */
    private function findCall(int $before, int $after): array
    {
        foreach ($this->moves as $moves) {
            if (isset($moves[$before][$after])) {
                return $moves[$before][$after];
            }
        }
        throw new \LogicException("No call goes from {$before} to {$after}");
    }

    /**
     * The states of the class as a TLA+ module and its configuration. Finds them first.
     *
     * @return array{string, string, string, list<string>, list<string>}|ObjectReport name, module, configuration, notes, skipped; or why there is none
     */
    public function translate(): array|ObjectReport
    {
        $this->needsGraph = true;
        $report = $this->run();
        if (!in_array($report->status, ['ok', 'violation'], true) || $report->exitCode === 12) {
            return $report;
        }
        [$module, $config] = $this->interpreter->guard(fn () => $this->writeGraph(true));
        preg_match('/MODULE (\w+)/', $module, $name);
        return [$name[1] ?? $this->class->shortName, $module, $config, $report->notes, $report->skipped];
    }

    // The report

    private function labelOf(string $key): string
    {
        return isset($this->eventually[$key]) ? "#[Eventually] of {$this->eventually[$key][0]->getLabel()}" : "#[Refines] of {$this->refinements[$key]->method->getLabel()}, {$this->refinements[$key]->module}!{$this->refinements[$key]->specification}";
    }

    /** @return list<string> what is only checked when the search ends without an error */
    private function getTemporalLabels(): array
    {
        return array_map($this->labelOf(...), [...array_keys($this->eventually), ...array_keys($this->refinements)]);
    }

    /** @return array{name: string, file: string, line: int} */
    private static function describe(FunctionDef $method, ?string $name = null): array
    {
        return ['name' => $name ?? $method->getLabel(), 'file' => $method->file, 'line' => $method->getLine()];
    }

    /** @return list<array<string, mixed>> the calls that lead to a state */
    private function trace(int $state): array
    {
        $steps = [];
        for ($at = $state; $at !== null; $at = $this->from[$at][0]) {
            $steps[] = $this->from[$at][1] + ['state' => $this->readState($this->states[$at])];
        }
        return array_reverse($steps);
    }

    /** @return array<string, array{string, mixed}> */
    private function readState(Memory $memory): array
    {
        $state = [];
        $variables = $memory->getObject()->props;
        foreach ($this->functions === null ? [] : $memory->getStaticVariables() as $function => $values) {
            foreach ($values as $name => $value) {
                $variables[$name . ' of ' . substr((string) strrchr("\\" . ltrim((string) $function, ':'), '\\'), 1) . '()'] = $value;
            }
        }
        foreach ($variables as $name => $value) {
            $state[(string) $name] = [Memory::show($value, $this->interpreter), Memory::toJson($value, $this->interpreter)];
        }
        return $state;
    }

    private function showState(Memory $memory): string
    {
        $items = [];
        foreach ($this->readState($memory) as $name => [$text]) {
            $items[] = "\${$name} = {$text}";
        }
        return implode(', ', $items);
    }

    /**
     * @param array{string, int}|null $place
     * @param array{name: string, file: string, line: int}|null $violated
     * @param list<string> $notChecked
     * @param list<array<string, mixed>> $steps
     * @param array<string, mixed>|null $failedCall
     * @param array<string, mixed>|null $loopCall
     * @param list<array{name: string, file: string, line: int}> $alsoViolated
     */
    private function report(string $status, int $exitCode, ?string $problem, ?array $place, ?array $violated, array $notChecked, array $steps = [], ?array $failedCall = null, ?int $loopsTo = null, ?array $loopCall = null, array $alsoViolated = []): ObjectReport
    {
        // The one that violates something is counted, though its constraints were not asked.
        $inside = array_filter($this->isInside + array_fill_keys(array_keys($this->states), true));
        $checked = [];
        foreach ($this->claims as $name => [$type, $line, $file]) {
            $checked[] = ['name' => "the PHPDoc type of {$this->class->shortName}::\${$name}, {$type}", 'file' => $file, 'line' => $line];
        }
        foreach ($this->invariants as $method) {
            $checked[] = self::describe($method);
        }
        foreach ($this->always as $method) {
            $checked[] = self::describe($method);
        }
        foreach ($notChecked === [] ? [...array_keys($this->eventually), ...array_keys($this->refinements)] : [] as $key) {
            $checked[] = self::describe($this->eventually[$key][0] ?? $this->refinements[$key]->method, $this->labelOf($key));
        }
        $notes = [...($this->reason === null ? [] : ["There is no exact translation to TLA+ ({$this->reason}), so TLA-PHP ran the code itself, in every order of calls"]), ...$this->describeCode(), ...array_keys($this->interpreter->notes)];
        $named = $this->symmetry?->findNamed($this->interpreter->program->getOwnFiles());
        if ($named !== null) {
            $notes[] = $named;
        }
        if ($this->view !== null) {
            $notes[] = "Of the states with the same {$this->view->getLabel()}, only the first was looked at, because of #[View]";
        }
        if ($this->symmetry !== null) {
            $notes[] = 'States that only differ in which case is which were looked at once, because of #[Symmetric] on ' . self::join(array_map(static fn (ClassDef $enum) => $enum->shortName, array_values($this->symmetry->enums))) . $this->symmetry->describeObstacle();
        }
        if ($checked === []) {
            $notes[] = "{$this->class->file}:{$this->class->node->getStartLine()}: {$this->class->shortName} " . ($this->functions === null ? 'has nothing to check; mark a boolean method' : 'have nothing to check; mark a boolean function') . ' with #[Invariant]';
        }
        array_push($notes, ...array_values($this->broken));
        $writers = $status === 'ok' ? $this->findWriters() : [];
        $idle = array_intersect_key(array_diff_key($writers, $this->changing), $this->finished);
        foreach ($idle as $key => $line) {
            $notes[] = Report::describeIdle($this->actions[$key]->getLabel(), $this->actions[$key]->file, $line);
        }
        return new ObjectReport($this->class->name, $this->class->file, $status, $exitCode, $problem, $place, $violated, $steps, $failedCall, $loopsTo, $loopCall, $checked, $notChecked, $this->skipped, $notes, $this->constraints !== [], count($inside), $this->generated, $inside === [] ? 0 : max(array_intersect_key($this->depths, $inside)), $alsoViolated, $status === 'ok' ? array_values(array_map(static fn (FunctionDef $method) => $method->getLabel(), array_diff_key($this->actions, $this->finished))) : [], $idle !== [] && count($idle) === count($writers));
    }

    /** @return array<string, int> the actions that plainly can change the object, and the line where */
    private function findWriters(): array
    {
        $find = function (string $name): ?Node\Stmt\ClassMethod {
            $node = $this->class->getMethod($name)?->node;
            return $node instanceof Node\Stmt\ClassMethod ? $node : null;
        };
        return array_filter(array_map(static fn (FunctionDef $method) => $method->node instanceof Node\Stmt\ClassMethod ? Writes::find($method->node, $find) : null, $this->actions), is_int(...));
    }
}
