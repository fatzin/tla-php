<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\Instance;

/** `I(p) == INSTANCE M WITH ...`, used as `I(1)!Op`. */
final class NamedInstance implements Entry
{
    /** The instance scope when it takes no parameters, built once. */
    public ?Scope $cached = null;
    /** @var array<string, Scope> scopes by the keys of the arguments, when they are values */
    public array $byArguments = [];

    /** @param array<string, mixed> $locals names the substitutions may use, for an instance defined in a LET */
    public function __construct(public readonly Instance $instance, public readonly Scope $scope, public readonly array $locals = [])
    {
    }
}
