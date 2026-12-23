<?php

declare(strict_types=1);

namespace TlaPhp\Config;

/** A parsed TLC model configuration (.cfg file). */
final class ModelConfig
{
    public ?string $init = null;
    public ?string $next = null;
    public ?string $specification = null;
    /** @var list<string> */
    public array $invariants = [];
    /** @var list<string> */
    public array $properties = [];
    /** @var list<string> */
    public array $constraints = [];
    /** @var list<string> */
    public array $actionConstraints = [];
    /** @var list<ConstantOverride> */
    public array $constants = [];
    public ?string $symmetry = null;
    public ?string $view = null;
    public ?string $alias = null;
    public ?string $postcondition = null;
    /** Null when the file does not say; TLC then checks for deadlock. */
    public ?bool $checkDeadlock = null;
}
