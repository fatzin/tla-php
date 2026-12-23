<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Ast\At;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoolLiteral;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CartesianProduct;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\ConstantDecl;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\FunctionSet;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Instance;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\NumberLiteral;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\RecursiveDecl;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\StringLiteral;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Theorem;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Ast\VariableDecl;

/**
 * Prints a syntax tree as an S-expression, one unit per line.
 * Used by `tla parse` and by the parser tests.
 */
final class AstPrinter
{
    public static function print(Node $node): string
    {
        return match (true) {
            $node instanceof Module => self::printModule($node),
            $node instanceof NumberLiteral => $node->value,
            $node instanceof StringLiteral => json_encode($node->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $node instanceof BoolLiteral => $node->value ? 'TRUE' : 'FALSE',
            $node instanceof OpApply => self::printName($node),
            $node instanceof Unary => self::list($node->operator, [$node->operand]),
            $node instanceof Postfix => self::list($node->operator, [$node->operand]),
            $node instanceof Binary => self::list($node->operator, [$node->left, $node->right]),
            $node instanceof Junction => self::list($node->operator, $node->items),
            $node instanceof Quantified => "({$node->quantifier} " . self::printBounds($node->bounds) . ' ' . self::print($node->body) . ')',
            $node instanceof TemporalQuantified => "({$node->quantifier} [" . implode(' ', $node->names) . '] ' . self::print($node->body) . ')',
            $node instanceof Choose => '(CHOOSE ' . self::printBounds([$node->bound]) . ' ' . self::print($node->body) . ')',
            $node instanceof SetEnum => self::list('set', $node->elements),
            $node instanceof SetFilter => '(filter ' . self::printBounds([$node->bound]) . ' ' . self::print($node->predicate) . ')',
            $node instanceof SetMap => '(map ' . self::print($node->element) . ' ' . self::printBounds($node->bounds) . ')',
            $node instanceof Tuple => self::list('tuple', $node->elements),
            $node instanceof CartesianProduct => self::list('\X', $node->sets),
            $node instanceof FunctionCtor => '(fn ' . self::printBounds($node->bounds) . ' ' . self::print($node->body) . ')',
            $node instanceof FunctionApply => self::list('apply', [$node->function, ...$node->args]),
            $node instanceof FunctionSet => self::list('->', [$node->domain, $node->range]),
            $node instanceof RecordCtor => '(record' . self::printFields($node->fields) . ')',
            $node instanceof RecordSet => '(recordset' . self::printFields($node->fields) . ')',
            $node instanceof FieldAccess => '(. ' . self::print($node->record) . " {$node->field})",
            $node instanceof Except => self::printExcept($node),
            $node instanceof At => '@',
            $node instanceof IfThenElse => self::list('IF', [$node->condition, $node->then, $node->else]),
            $node instanceof CaseExpr => self::printCase($node),
            $node instanceof LetIn => '(LET [' . implode(' ', array_map(self::print(...), $node->definitions)) . '] ' . self::print($node->body) . ')',
            $node instanceof BoxAction => self::list('[]_', [$node->action, $node->subscript]),
            $node instanceof AngleAction => self::list('<<>>_', [$node->action, $node->subscript]),
            $node instanceof Fairness => self::list($node->kind, [$node->subscript, $node->action]),
            $node instanceof Label => "(:: {$node->name}" . ($node->params === [] ? '' : '[' . implode(' ', $node->params) . ']') . ' ' . self::print($node->body) . ')',
            $node instanceof Lambda => '(LAMBDA [' . implode(' ', $node->params) . '] ' . self::print($node->body) . ')',
            $node instanceof OperatorDef => self::printOperatorDef($node),
            $node instanceof FunctionDef => "(fundef {$node->name} " . self::printBounds($node->bounds) . ' ' . self::print($node->body) . ')',
            $node instanceof ConstantDecl => '(constants ' . self::printDecls($node->constants) . ')',
            $node instanceof VariableDecl => '(variables ' . implode(' ', $node->names) . ')',
            $node instanceof RecursiveDecl => '(recursive ' . self::printDecls($node->operators) . ')',
            $node instanceof Instance => self::printInstance($node),
            $node instanceof Assume => '(assume' . ($node->name === null ? '' : " {$node->name}") . ' ' . self::print($node->body) . ')',
            $node instanceof Theorem => '(theorem' . ($node->name === null ? '' : " {$node->name}") . ' ' . self::print($node->body) . ')',
            $node instanceof OpDecl => self::printDecls([$node]),
            $node instanceof Bound => self::printBounds([$node]),
            default => throw new \LogicException('Cannot print ' . $node::class),
        };
    }

    private static function printModule(Module $module): string
    {
        $lines = ["(module {$module->name}" . ($module->extends === [] ? '' : ' (extends ' . implode(' ', $module->extends) . ')')];
        foreach ($module->units as $unit) {
            $lines[] = '  ' . self::print($unit);
        }
        return implode("\n", $lines) . ')';
    }

    private static function printName(OpApply $node): string
    {
        $segments = array_map(
            fn (OpApply $segment) => $segment->args === [] ? $segment->name : self::list($segment->name, $segment->args),
            $node->prefix,
        );
        $name = implode('!', [...$segments, $node->name]);
        return $node->args === [] ? $name : self::list($name, $node->args);
    }

    /** @param list<Bound> $bounds */
    private static function printBounds(array $bounds): string
    {
        $parts = [];
        foreach ($bounds as $bound) {
            $names = implode(' ', $bound->names);
            $names = $bound->isTuple ? "<<{$names}>>" : $names;
            $parts[] = $bound->set === null ? $names : "{$names} \\in " . self::print($bound->set);
        }
        return '[' . implode(', ', $parts) . ']';
    }

    /** @param array<string, Node> $fields */
    private static function printFields(array $fields): string
    {
        $text = '';
        foreach ($fields as $name => $value) {
            $text .= " ({$name} " . self::print($value) . ')';
        }
        return $text;
    }

    private static function printExcept(Except $node): string
    {
        $updates = [];
        foreach ($node->updates as $update) {
            $path = '';
            foreach ($update->path as $element) {
                $path .= is_string($element)
                    ? ".{$element}"
                    : '[' . implode(', ', array_map(self::print(...), $element)) . ']';
            }
            $updates[] = "(!{$path} " . self::print($update->value) . ')';
        }
        return '(EXCEPT ' . self::print($node->function) . ' ' . implode(' ', $updates) . ')';
    }

    private static function printCase(CaseExpr $node): string
    {
        $arms = array_map(
            fn ($arm) => '(' . self::print($arm->condition) . ' ' . self::print($arm->value) . ')',
            $node->arms,
        );
        if ($node->other !== null) {
            $arms[] = '(OTHER ' . self::print($node->other) . ')';
        }
        return '(CASE ' . implode(' ', $arms) . ')';
    }

    private static function printOperatorDef(OperatorDef $node): string
    {
        $params = $node->params === [] ? '' : ' [' . self::printDecls($node->params) . ']';
        $local = $node->isLocal ? 'local ' : '';
        return "({$local}def {$node->name}{$params} " . self::print($node->body) . ')';
    }

    private static function printInstance(Instance $node): string
    {
        $text = '(' . ($node->isLocal ? 'local ' : '') . 'instance ';
        if ($node->name !== null) {
            $text .= $node->name . ($node->params === [] ? '' : '[' . self::printDecls($node->params) . ']') . ' ';
        }
        $text .= $node->module;
        foreach ($node->substitutions as $name => $value) {
            $text .= " ({$name} <- " . self::print($value) . ')';
        }
        return $text . ')';
    }

    /** @param list<OpDecl> $decls */
    private static function printDecls(array $decls): string
    {
        return implode(' ', array_map(fn (OpDecl $decl) => $decl->arity === 0 ? $decl->name : "{$decl->name}/{$decl->arity}", $decls));
    }

    /** @param list<Node> $items */
    private static function list(string $head, array $items): string
    {
        return '(' . implode(' ', [$head, ...array_map(self::print(...), $items)]) . ')';
    }
}
