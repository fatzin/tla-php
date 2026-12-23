<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** One call of a function: its variables and what `$this`, `self` and `static` mean in it. */
final class Scope
{
    /** @var array<string, mixed> */
    public array $vars = [];
    public int $line = 0;
    public mixed $return = null;
    /** Where a `goto` goes to. */
    public ?string $goto = null;
    /** Whether the caller writes to what it returns, so that `return` has to keep the place itself. */
    public bool $wantsPlace = false;
    /** @var array{mixed}|null a reference to the place that was returned */
    public ?array $place = null;
    /** @var array<int|string, mixed> the arguments, for func_get_args() */
    public array $args = [];
    public ?GeneratorRun $generator = null;
    /** The function of PHP that made this call, such as array_map, with its arguments. */
    /** @var array{?Scope, string, array<int|string, mixed>}|null */
    public ?array $through = null;
    /** What the caller wrote to include this file. */
    public ?string $include = null;
    /** Whose its static variables are, for a file that is included: each time it has new ones. */
    public ?string $statics = null;

    /** Whether it is of a constant expression, such as the value of a constant or of an attribute. */
    public bool $isConstant = false;
    /** Whether PHP shows the line of the expression, and not that of the code that asked for its value: only in classes. */
    public bool $hasPlace = false;
    /** Whether it makes the object of an attribute, which has no line of its own in a trace. */
    public bool $isAttribute = false;
    /** Whether PHP does without this call: a loop over an object of its own asks no method. */
    public bool $isHidden = false;

    /** Whether the value of a constant or the default of a parameter is evaluated in it now. */
    public bool $isInitial = false;
    /** Whether it returned a value where a reference was wanted. */
    public bool $tellsReturn = false;
    /** How many `try` it is in, where PHP converts what is returned before it does the rest. */
    public int $tries = 0;
    /** Whether what it returns has its type already. */
    public bool $isChecked = false;
    /** The exception that a `return` in a `finally` put aside. */
    public ?Obj $discarded = null;

    public function __construct(
        public readonly FunctionDef $function,
        /** Who called it, or who went on with it when it is a generator. */
        public ?Scope $caller,
        public readonly ?Obj $object = null,
        /** The class whose code this is: `self`. */
        public readonly ?ClassDef $class = null,
        /** The class it was called on: `static`. */
        public readonly ?ClassDef $static = null,
        public readonly ?Lambda $lambda = null,
        public readonly bool $isStub = false,
    ) {
        $this->line = $function->getLine();
    }
}
