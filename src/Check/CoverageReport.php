<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Compiler;
use TlaPhp\Eval\Coverage;
use TlaPhp\Eval\CoverageFrame;
use TlaPhp\Eval\DeclaredConstant;
use TlaPhp\Eval\DefinedFunction;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\EntryOperator;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\At;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CartesianProduct;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\FunctionSet;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\NumberLiteral;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\StringLiteral;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Ast\VariableDecl;
use TlaPhp\Syntax\Extents;
use TlaPhp\Syntax\Span;

/**
 * Prints what Coverage counted, in the layout of TLC's -coverage: each
 * predicate with its states, and below it its expressions with how many times
 * each was evaluated.
 *
 * The tree is made here by walking the specification as TLC's CostModelCreator
 * does: through the definitions, with one copy of a body for each call. TLC also
 * prints a cost after some counts, which depends on how it represents sets; it
 * is left out.
 */
final class CoverageReport
{
    /** @var list<string> bodies being walked, to stop at recursive ones */
    private array $walking = [];
    /** @var array<string, true> the assignments of the next-state actions, by Coverage::key */
    private array $assignments = [];
    /** @var array<string, CoverageNode> the last use of each expression that an instance puts in place of a name */
    private array $substituted = [];
    /** @var array<string, list<array{OperatorDef|FunctionDef, array{int, int, int, int}}>>|null by file */
    private ?array $definitions = null;

    public function __construct(private readonly Model $model, private readonly Coverage $coverage)
    {
    }

    /**
     * @param array<string, int> $variables how many values each variable took
     * @param list<array{string, string|null, Expr, Scope, array<string, mixed>}> $predicates kind (see root), name (null for a part of a formula), and what is checked
     * @return list<array{0: int, 1: string, 2?: true}> number (see Messages) and text of each message, and whether it is a warning
     */
    public function lines(array $variables, array $predicates, float $seconds): array
    {
        $lines = [[Messages::COVERAGE_STARTED, 'The coverage statistics at ' . date('Y-m-d H:i:s') . ' (each line tells how many times an expression was evaluated).']];
        foreach ($this->placesOfVariables() as $name => $place) {
            if (isset($variables[$name])) {
                $lines[] = [Messages::COVERAGE_VARIABLE, "<{$name} {$place}>: {$variables[$name]}"];
            }
        }
        $trees = [];
        foreach ([true, false] as $isAction) {
            // Actions first: an assignment is shown as one also in ENABLED.
            foreach ($predicates as $index => [$kind, , $expr, $scope, $locals]) {
                if (($kind === 'next') === $isAction) {
                    $trees[$index] = $this->tree($expr, $scope, $locals, $this->coverage->root(self::root($kind, $expr)), $isAction);
                }
            }
        }
        $warnings = [];
        foreach ($predicates as $index => [$kind, $name, $expr]) {
            $root = $this->coverage->root(self::root($kind, $expr));
            $taken = $this->coverage->total($root, Coverage::TAKEN);
            $other = $this->coverage->total($root, Coverage::OTHER);
            $title = $name === null ? 'Action ' . $this->place($expr) : $this->title($name, $expr, $predicates[$index][3]);
            $lines[] = match ($kind) {
                'init' => [Messages::COVERAGE_INIT, "<{$title}>: {$taken}:" . ($taken + $other)],
                'next' => [Messages::COVERAGE_NEXT, "<{$title}>: {$other}:{$taken}"],
                'constraint' => [Messages::COVERAGE_CONSTRAINT, "<{$title}>: {$taken}:" . ($taken + $other)],
                default => [Messages::COVERAGE_PROPERTY, "<{$title}>"],
            };
            foreach ($trees[$index]->children as $child) {
                foreach ($child->lines() as $line) {
                    $lines[] = [Messages::COVERAGE_VALUE, $line];
                }
            }
            if ($kind === 'next' && $taken === 0) {
                $warnings[] = [Messages::GENERAL, "The action <{$title}> never happened." . self::explain($trees[$index]), true];
            }
        }
        $lines[] = [Messages::COVERAGE_ENDED, $seconds > 300
            ? 'End of statistics (a large model is checked faster without -coverage).'
            : 'End of statistics.'];
        return [...$lines, ...$warnings];
    }

    /** The name of the root frame of a predicate. */
    public static function root(string $kind, Expr $expr): string
    {
        return "{$kind} " . Coverage::key($expr);
    }

    /** Why an action never happened: conjuncts are evaluated in order, so the last one evaluated is the one that stops it. */
    private static function explain(CoverageNode $node): string
    {
        while (true) {
            $reached = array_values(array_filter($node->children, static fn (CoverageNode $child) => $child->wasReached()));
            if ($node->kind === '\E' && !$node->children[0]->wasReached()) {
                return " The set of \\E at {$node->location} was always empty.";
            }
            $isAround = $node->kind === '\E' || $node->kind === 'call';
            // `x > 5` is a call too: what is not an action is named whole.
            if ($reached === [] || ($isAround ? !$node->children[0]->hasAssignment() : $node->kind !== 'root' && $node->kind !== '/\\')) {
                break;
            }
            $node = $isAround ? $node->children[0] : end($reached);
        }
        return match (true) {
            !$node->wasReached() => ' Nothing of it was evaluated.',
            $node->kind === '\/' => " No case of {$node->location} was ever possible.",
            $node->kind === 'IF' || $node->isAssignment => " What stops it is in {$node->location}.",
            default => " This was never true when it was evaluated: {$node->location}.",
        };
    }

    // Places

    private function place(object $node, int|string|null $part = null): string
    {
        $extent = $this->model->extents?->of($node, $part);
        $module = Extents::moduleOf($node->span);
        return $extent === null ? "line {$node->span->line}, col {$node->span->column} of module {$module}" : Extents::format($extent, $module);
    }

    /** @return array<string, string> */
    private function placesOfVariables(): array
    {
        $places = [];
        foreach ($this->model->getLoader()->getModules() as $module) {
            foreach ($module->units as $unit) {
                foreach ($unit instanceof VariableDecl ? $unit->names : [] as $index => $name) {
                    $places[$name] ??= $this->place($unit, $index);
                }
            }
        }
        return $places;
    }

    /** The name of the definition that a predicate is in, where it is, and which part when it is not all of it. */
    private function title(string $name, Expr $expr, Scope $scope): string
    {
        while ($expr instanceof LetIn || $expr instanceof Label) {
            $expr = $expr->body;
        }
        $called = $expr instanceof OpApply ? $this->resolve($expr, $scope) : null;
        $extent = $this->model->extents?->of($expr);
        if ($extent === null) {
            return "{$name} " . $this->place($expr);
        }
        $found = null;
        foreach ($this->definitionsIn($expr->span->file) as [$definition, $body]) {
            if ([$body[0], $body[1]] <= [$extent[0], $extent[1]] && [$body[2], $body[3]] >= [$extent[2], $extent[3]]
                && ($found === null || [$body[0], $body[1]] >= [$found[1][0], $found[1][1]])) {
                $found = [$definition, $body];
            }
        }
        if ($called instanceof DefinedOperator && $extent !== null) {
            return "{$called->definition->name} " . $this->place($called->definition, 'head') . ' (' . implode(' ', $extent) . ')';
        }
        if ($found === null) {
            return "{$name} " . $this->place($expr);
        }
        return "{$found[0]->name} " . $this->place($found[0], 'head') . ($found[1] === $extent ? '' : ' (' . implode(' ', $extent) . ')');
    }

    /** @return list<array{OperatorDef|FunctionDef, array{int, int, int, int}}> each definition of a file, also in LET, and where its body is */
    private function definitionsIn(string $file): array
    {
        if ($this->definitions === null) {
            $this->definitions = [];
            foreach ($this->model->getLoader()->getModules() as $module) {
                $this->collectDefinitions($module->units);
            }
        }
        return $this->definitions[$file] ?? [];
    }

    private function collectDefinitions(mixed $node): void
    {
        if ($node instanceof OperatorDef || $node instanceof FunctionDef) {
            $body = $this->model->extents?->of($node->body);
            if ($body !== null) {
                $this->definitions[$node->span->file][] = [$node, $body];
            }
        }
        foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
            if (is_array($child) || (is_object($child) && !$child instanceof Span)) {
                $this->collectDefinitions($child);
            }
        }
    }

    // The tree

    /** @param array<string, mixed> $locals */
    private function tree(Expr $expr, Scope $scope, array $locals, CoverageFrame $root, bool $isAction): CoverageNode
    {
        $top = new CoverageNode('', 0, kind: 'root');
        $this->walking = [];
        $this->substituted = [];
        $this->walk($expr, $scope, array_fill_keys(array_keys($locals), true), $root, $top, $isAction);
        return $top;
    }

    /**
     * Adds an expression, and what it is made of, below a node.
     *
     * @param array<string, true|OperatorDef|FunctionDef|\ArrayObject<int, CoverageNode>> $env what each name bound
     *     around the expression is: a value, a LET definition, or an operator argument, as the list of its calls
     * @param CoverageFrame|null $frame null when it was never called
     * @param bool $isAction whether assignments can be made here
     * @return list<CoverageNode> what was added
     */
    private function walk(Expr $expr, Scope $scope, array $env, ?CoverageFrame $frame, CoverageNode $parent, bool $isAction): array
    {
        $before = count($parent->children);
        switch ($expr::class) {
            case NumberLiteral::class:
            case StringLiteral::class:
            case At::class:
                return [];
            case Label::class:
                return $this->walk($expr->body, $scope, $env, $frame, $parent, $isAction);
            case Lambda::class:
                return $this->walk($expr->body, $scope, [...$env, ...array_fill_keys($expr->params, true)], $frame, $parent, $isAction);
            case LetIn::class:
                foreach ($expr->definitions as $definition) {
                    if ($definition instanceof OperatorDef) {
                        // Definitions with parameters count at their calls.
                        $params = array_fill_keys(array_map(static fn (OpDecl $param) => $param->name, $definition->params), true);
                        $this->walk($definition->body, $scope, [...$env, ...$params], $params === [] ? $frame : null, $parent, $isAction);
                        $env[$definition->name] = $definition;
                    } elseif ($definition instanceof FunctionDef) {
                        $env[$definition->name] = $definition;
                        $this->walkFunction($definition, $scope, $env, $frame, $parent);
                    } elseif (isset($definition->name)) {
                        $env[$definition->name] = true;
                    }
                }
                $this->walk($expr->body, $scope, $env, $frame, $parent, $isAction);
                return array_slice($parent->children, $before);
        }
        $isAssignment = $expr instanceof Binary && in_array($expr->operator, ['=', '\in'], true) && $expr->left instanceof Postfix && $expr->left->operator === "'";
        if ($isAssignment && $isAction) {
            $this->assignments[Coverage::key($expr)] = true;
        }
        $isCall = ($expr instanceof OpApply || $expr instanceof Binary || $expr instanceof Unary) && $this->isCall($expr, $scope, $env);
        $parent->children[] = $node = new CoverageNode(
            $this->place($expr),
            $this->counted($frame, $expr),
            $isAssignment && isset($this->assignments[Coverage::key($expr)]),
            $expr instanceof Unary && $expr->operator === 'UNCHANGED',
            match (true) {
                $isCall => 'call',
                $expr instanceof Junction, $expr instanceof Binary => $expr->operator,
                $expr instanceof Quantified => $expr->quantifier,
                $expr instanceof IfThenElse, $expr instanceof CaseExpr => 'IF',
                default => '',
            },
        );
        $add = fn (Expr $child, bool $isActionToo = false) => $this->walk($child, $scope, $env, $frame, $node, $isAction && $isActionToo);
        switch ($expr::class) {
            case Junction::class:
                foreach ($expr->items as $item) {
                    $add($item, true);
                }
                break;
            case OpApply::class:
                $this->walkCall($expr, $expr->args, $scope, $env, $frame, $node, $isAction);
                break;
            case Binary::class:
                if ($isCall) {
                    $this->walkCall($expr, [$expr->left, $expr->right], $scope, $env, $frame, $node, $isAction);
                    break;
                }
                $add($expr->left, $expr->operator === '/\\' || $expr->operator === '\/');
                $add($expr->right, in_array($expr->operator, ['/\\', '\/', '=>'], true));
                break;
            case Unary::class:
                $isCall ? $this->walkCall($expr, [$expr->operand], $scope, $env, $frame, $node, $isAction) : $add($expr->operand);
                break;
            case Postfix::class:
                $add($expr->operand);
                break;
            case Quantified::class:
                $this->walkBound($expr->body, $expr->bounds, $scope, $env, $frame, $node, $isAction);
                break;
            case Choose::class:
                $this->walkBound($expr->body, [$expr->bound], $scope, $env, $frame, $node, false);
                break;
            case SetFilter::class:
                $this->walkBound($expr->predicate, [$expr->bound], $scope, $env, $frame, $node, false);
                break;
            case SetMap::class:
                $this->walkBound($expr->element, $expr->bounds, $scope, $env, $frame, $node, false);
                break;
            case FunctionCtor::class:
                $this->walkBound($expr->body, $expr->bounds, $scope, $env, $frame, $node, false);
                break;
            case SetEnum::class:
            case Tuple::class:
                array_map($add, $expr->elements);
                break;
            case CartesianProduct::class:
                array_map($add, $expr->sets);
                break;
            case FunctionApply::class:
                $add($expr->function);
                $index = count($expr->args) === 1 ? $node : self::group($this->place($expr, 'arguments'), $node, $this->counted($frame, new Tuple($expr->args, $expr->span)));
                foreach ($expr->args as $arg) {
                    $this->walk($arg, $scope, $env, $frame, $index, false);
                }
                break;
            case FieldAccess::class:
                $add($expr->record);
                break;
            case FunctionSet::class:
                $add($expr->domain);
                $add($expr->range);
                break;
            case RecordCtor::class:
            case RecordSet::class:
                foreach ($expr->fields as $name => $field) {
                    $this->walk($field, $scope, $env, $frame, self::group($this->place($expr, (string) $name), $node), false);
                }
                break;
            case Except::class:
                $add($expr->function);
                foreach ($expr->updates as $update) {
                    $pair = self::group($this->place($update), $node);
                    $path = self::group($pair->location, $pair);
                    $position = 0;
                    foreach ($update->path as $step) {
                        if (is_array($step) && count($step) > 1) {
                            $tuple = new Tuple($step, Compiler::spanOfStep($update->span, $position));
                            $group = self::group($path->location, $path, $this->counted($frame, $tuple));
                            foreach ($step as $index) {
                                $this->walk($index, $scope, $env, $frame, $group, false);
                            }
                        } elseif (is_array($step)) {
                            $this->walk($step[0], $scope, $env, $frame, $path, false);
                        }
                        $position++;
                    }
                    $this->walk($update->value, $scope, $env, $frame, $pair, false);
                }
                break;
            case IfThenElse::class:
                $add($expr->condition);
                $add($expr->then, true);
                $add($expr->else, true);
                break;
            case CaseExpr::class:
                foreach ([...$expr->arms, ...($expr->other === null ? [] : [null])] as $index => $arm) {
                    $pair = self::group($this->place($expr, $index), $node);
                    if ($arm !== null) {
                        $this->walk($arm->condition, $scope, $env, $frame, $pair, false);
                    }
                    $this->walk($arm->value ?? $expr->other, $scope, $env, $frame, $pair, $isAction);
                }
                break;
            case BoxAction::class:
            case AngleAction::class:
                $add($expr->action, true);
                $add($expr->subscript);
                break;
        }
        return [$node];
    }

    private function counted(?CoverageFrame $frame, Expr|FunctionDef $expr): int
    {
        return $frame === null ? 0 : $this->coverage->total($frame, Coverage::key($expr));
    }

    /** A piece that SANY has a node for and the syntax tree here does not, such as `a |-> 1`. */
    private static function group(string $location, CoverageNode $parent, int $count = 0): CoverageNode
    {
        return $parent->children[] = new CoverageNode($location, $count);
    }

    /**
     * @param list<Bound> $bounds
     * @param array<string, mixed> $env
     */
    private function walkBound(Expr $body, array $bounds, Scope $scope, array $env, ?CoverageFrame $frame, CoverageNode $node, bool $isAction): void
    {
        $inner = $env;
        foreach ($bounds as $bound) {
            $inner = [...$inner, ...array_fill_keys($bound->names, true)];
        }
        // An empty node keeps the place of the body, which comes first.
        $this->walk($body, $scope, $inner, $frame, $node, $isAction);
        if ($node->children === []) {
            $node->children[] = new CoverageNode($node->location, 0);
        }
        foreach ($bounds as $bound) {
            if ($bound->set !== null) {
                $this->walk($bound->set, $scope, $env, $frame, $node, false);
            }
        }
    }

    /** @param array<string, mixed> $env */
    private function walkFunction(FunctionDef $definition, Scope $scope, array $env, ?CoverageFrame $frame, CoverageNode $parent): void
    {
        $parent->children[] = $node = new CoverageNode($this->place($definition), $this->counted($frame, $definition));
        $this->walkBound($definition->body, $definition->bounds, $scope, $env, $frame, $node, false);
    }

    // Calls

    /** @param array<string, mixed> $env */
    private function isCall(OpApply|Binary|Unary $expr, Scope $scope, array $env): bool
    {
        if ($expr instanceof OpApply) {
            return true;
        }
        return ($env[$expr->operator] ?? $scope->entries[$expr->operator] ?? null) !== null;
    }

    /**
     * The body of the operator called, then the arguments.
     *
     * @param list<Expr> $args
     * @param array<string, mixed> $env
     */
    private function walkCall(OpApply|Binary|Unary $call, array $args, Scope $scope, array $env, ?CoverageFrame $frame, CoverageNode $node, bool $isAction): void
    {
        $name = $call instanceof OpApply ? $call->name : $call->operator;
        $isLocal = isset($env[$name]) && !($call instanceof OpApply && $call->prefix !== []);
        $entry = $isLocal ? $env[$name] : $this->resolve($call, $scope);
        $params = match (true) {
            $entry instanceof OperatorDef => $entry->params,
            $entry instanceof DefinedOperator => $entry->definition->params,
            default => [],
        };
        // The calls that the body makes of each operator it is given: the operator is then shown under them too.
        $calls = [];
        foreach ($args as $index => $arg) {
            if (($params[$index]->arity ?? 0) > 0) {
                $passed = $arg instanceof OpApply && $arg->prefix === [] ? $env[$arg->name] ?? null : null;
                $calls[$index] = $passed instanceof \ArrayObject ? $passed : new \ArrayObject();
            }
        }
        $bound = [];
        foreach ($params as $index => $param) {
            $bound[$param->name] = $calls[$index] ?? true;
        }
        $callee = $frame->children[Coverage::callKey($call->span)] ?? null;
        if ($entry instanceof \ArrayObject) {
            $entry[] = $node;
        } elseif ($entry instanceof OperatorDef) {
            $this->walkBody($entry->body, $scope, [...$env, ...$bound], $callee, $node, $isAction);
        } elseif ($entry instanceof FunctionDef) {
            $this->walkBody($entry, $scope, $env, null, $node, false);
        } elseif ($entry instanceof Entry) {
            $this->walkEntry($name, $entry, $bound, $callee, $frame, $node, $isAction);
        }
        foreach ($args as $index => $arg) {
            $added = $arg instanceof OpApply && $arg->args === [] && isset($calls[$index]) && !(($env[$arg->name] ?? null) instanceof \ArrayObject)
                ? $this->walkPassed($arg, $scope, $env, $frame, $node, $isAction)
                : (isset($calls[$index]) && !$arg instanceof Lambda ? [] : $this->walk($arg, $scope, $env, $frame, $node, false));
            foreach ($calls[$index] ?? [] as $user) {
                array_push($user->children, ...$added);
            }
        }
    }

    /** @param array<string, mixed> $bound the parameters of the definition */
    private function walkEntry(string $name, Entry $entry, array $bound, ?CoverageFrame $callee, ?CoverageFrame $frame, CoverageNode $node, bool $isAction): void
    {
        if ($entry instanceof DefinedOperator || $entry instanceof DefinedFunction) {
            $this->walkSubstitutions($entry->scope, $frame ?? $callee, $node);
            $this->walkBody($entry instanceof DefinedFunction ? $entry->definition : $entry->definition->body, $entry->scope, $bound, $callee, $node, $isAction);
        } elseif ($entry instanceof DeclaredConstant && $entry->arity > 0) {
            // An operator that the configuration puts in place of the constant.
            $replacement = null;
            try {
                $replacement = $entry->scope->model?->getConstant($name, $this->model->module->span);
            } catch (TlaError) {
            }
            if ($replacement instanceof EntryOperator && $replacement->entry instanceof DefinedOperator) {
                $params = array_map(static fn (OpDecl $param) => $param->name, $replacement->entry->definition->params);
                $this->walkBody($replacement->entry->definition->body, $replacement->entry->scope, array_fill_keys($params, true), $callee, $node, $isAction);
            }
        }
    }

    /** @param array<string, mixed> $env */
    private function walkBody(Expr|FunctionDef $body, Scope $scope, array $env, ?CoverageFrame $frame, CoverageNode $node, bool $isAction): void
    {
        $key = Coverage::key($body);
        // What comes with TLA-PHP is not the user's, as TLC leaves out its standard modules.
        if (in_array($key, $this->walking, true) || str_starts_with($body->span->file, dirname(__DIR__, 2) . '/modules/')) {
            return;
        }
        $this->walking[] = $key;
        if ($body instanceof FunctionDef) {
            $this->walkFunction($body, $scope, $env, $frame, $node);
        } else {
            $this->walk($body, $scope, $env, $frame, $node, $isAction);
        }
        array_pop($this->walking);
    }

    /**
     * An operator given to another by its name: its body counts here.
     *
     * @param array<string, mixed> $env
     * @return list<CoverageNode>
     */
    private function walkPassed(OpApply $arg, Scope $scope, array $env, ?CoverageFrame $frame, CoverageNode $node, bool $isAction): array
    {
        $before = count($node->children);
        $callee = $frame->children[Coverage::callKey($arg->span)] ?? null;
        $entry = $arg->prefix === [] && isset($env[$arg->name]) ? $env[$arg->name] : $this->resolve($arg, $scope);
        [$definition, $bodyScope, $bodyEnv] = match (true) {
            $entry instanceof OperatorDef => [$entry, $scope, $env],
            $entry instanceof DefinedOperator => [$entry->definition, $entry->scope, []],
            default => [null, $scope, []],
        };
        if ($definition !== null) {
            $params = array_fill_keys(array_map(static fn (OpDecl $param) => $param->name, $definition->params), true);
            $this->walkBody($definition->body, $bodyScope, [...$bodyEnv, ...$params], $callee, $node, $isAction);
        }
        return array_slice($node->children, $before);
    }

    /** What an instance puts in place of the names of its module. TLC counts them at the last call that needs them. */
    private function walkSubstitutions(Scope $scope, ?CoverageFrame $frame, CoverageNode $node): void
    {
        $root = $frame?->root();
        foreach ($scope->substitutions as $substitution) {
            $key = Coverage::key($substitution->expr);
            if (isset($this->substituted[$key])) {
                self::clear($this->substituted[$key]);
            }
            $env = array_fill_keys(array_keys($substitution->locals), true);
            $added = $this->walk($substitution->expr, $substitution->scope, $env, $root === null ? null : $this->coverage->substitutions($root), $node, false);
            if ($added !== []) {
                $this->substituted[$key] = $added[0];
            }
        }
    }

    private static function clear(CoverageNode $node): void
    {
        $node->count = 0;
        foreach ($node->children as $child) {
            self::clear($child);
        }
    }

    private function resolve(OpApply|Binary|Unary $call, Scope $scope): ?Entry
    {
        if (!$call instanceof OpApply) {
            return $scope->entries[$call->operator] ?? null;
        }
        try {
            return $this->model->evaluator->resolveGeneric($call, $scope);
        } catch (TlaError) {
            return null;
        }
    }
}
