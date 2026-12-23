<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/** Writes the condition of an assert() as the message of its failure does. */
final class AssertText
{
    /** Each operator with its priority and those of its operands. */
    private const array OPERATORS = [
        '+' => [200, 200, 201], '-' => [200, 200, 201], '*' => [210, 210, 211], '/' => [210, 210, 211], '%' => [210, 210, 211], '<<' => [190, 190, 191], '>>' => [190, 190, 191], '.' => [185, 185, 186],
        '|' => [140, 140, 141], '&' => [160, 160, 161], '^' => [150, 150, 151], '===' => [170, 171, 171], '!==' => [170, 171, 171], '==' => [170, 171, 171], '!=' => [170, 171, 171], '<>' => [170, 171, 171],
        '<' => [180, 181, 181], '<=' => [180, 181, 181], '>' => [180, 181, 181], '>=' => [180, 181, 181], '<=>' => [180, 181, 181], '**' => [250, 251, 250], 'xor' => [40, 40, 41],
        '&&' => [130, 130, 131], 'and' => [130, 130, 131], '||' => [120, 120, 121], 'or' => [120, 120, 121], '??' => [110, 111, 110], '|>' => [183, 183, 184],
    ];

    /** The code of the file, which says what the parser does not keep. */
    private static ?string $source = null;

    /** @return string|null null for what this cannot write */
    public static function write(Node\Arg $condition, ?string $source = null): ?string
    {
        self::$source = $source;
        try {
            return 'assert(' . self::arguments([$condition]) . ')';
        } catch (\UnexpectedValueException) {
            return null;
        } finally {
            self::$source = null;
        }
    }

    /** @var (\Closure(Expr\Closure|Expr\ArrowFunction): string)|null how to write a closure where PHP compiled the code, so that all names are full */
    private static ?\Closure $compiled = null;

    /**
     * An expression that PHP keeps, such as the default of a parameter, as it writes it.
     *
     * @param \Closure(Expr\Closure|Expr\ArrowFunction): string $closure
     * @return string|null null for what this cannot write
     */
    public static function writeExpression(Expr $e, \Closure $closure): ?string
    {
        self::$compiled = $closure;
        try {
            return self::expression($e, 0);
        } catch (\UnexpectedValueException) {
            return null;
        } finally {
            self::$compiled = null;
        }
    }

    /** A name as the compiled code has it: with a backslash if it was written with one, or stands for another name. */
    public static function nameOfClass(Node\Name $name): string
    {
        $written = $name->getAttribute('originalName');
        return $written instanceof Node\Name && !$written instanceof Node\Name\FullyQualified && $written->toString() === $name->toString() ? $name->toString() : $name->toCodeString();
    }

    private static function name(Node $name): string
    {
        if ($name instanceof Node\Name && self::$compiled !== null) {
            $full = $name->getAttribute('namespacedName');
            return $full instanceof Node\Name ? $full->toString() : $name->toCodeString();
        }
        if ($name instanceof Node\Name) {
            $written = $name->getAttribute('originalName');
            return $written instanceof Node\Name ? $written->toCodeString() : $name->toCodeString();
        }
        return self::expression($name, 0);
    }

    /** @param array<Node\Name> $names */
    private static function names(array $names, string $separator = ', '): string
    {
        return implode($separator, array_map(self::name(...), $names));
    }

    /** What follows `$`, `->` or `::`. */
    private static function member(Node|string $name): string
    {
        if (is_string($name) || $name instanceof Node\Identifier || $name instanceof Node\VarLikeIdentifier || $name instanceof Scalar\String_) {
            $text = $name instanceof Scalar\String_ ? $name->value : (string) $name;
            return preg_match('/^[a-zA-Z_\x7f-\xff][\w\x7f-\xff]*$/', $text) === 1 ? $text : "{{$text}}";
        }
        return $name instanceof Expr\Variable ? self::expression($name, 0) : '{' . self::expression($name, 0) . '}';
    }

    /** @param array<Node\Arg|Node\VariadicPlaceholder> $nodes */
    private static function arguments(array $nodes): string
    {
        return implode(', ', array_map(static fn (Node $node) => !$node instanceof Node\Arg ? '...' : ($node->name === null ? '' : "{$node->name}: ") . ($node->unpack ? '...' : '') . self::expression($node->value, 20), $nodes));
    }

    private static function type(Node $type): string
    {
        return match (true) {
            $type instanceof Node\NullableType => '?' . self::type($type->type),
            $type instanceof Node\UnionType => implode('|', array_map(self::type(...), $type->types)),
            $type instanceof Node\IntersectionType => implode('&', array_map(self::type(...), $type->types)),
            $type instanceof Node\Name => self::name($type),
            $type instanceof Node\Identifier => $type->toString(),
            default => throw new \UnexpectedValueException(),
        };
    }

    private static function visibility(int $flags, bool $isMember = false): string
    {
        $text = match (true) {
            ($flags & Modifiers::PROTECTED) !== 0 => 'protected ',
            ($flags & Modifiers::PRIVATE) !== 0 => 'private ',
            ($flags & Modifiers::PUBLIC) !== 0 || $isMember => 'public ',
            default => '',
        };
        return $text . match (true) {
            ($flags & Modifiers::PRIVATE_SET) !== 0 => 'private(set) ',
            ($flags & Modifiers::PROTECTED_SET) !== 0 => 'protected(set) ',
            ($flags & Modifiers::PUBLIC_SET) !== 0 => 'public(set) ',
            default => '',
        };
    }

    /** @param array<int, string> $words by the modifier that each stands for, in the order PHP writes them */
    private static function modifiers(int $flags, array $words): string
    {
        return implode('', array_map(static fn (int $flag, string $word) => ($flags & $flag) !== 0 ? "{$word} " : '', array_keys($words), $words));
    }

    /** @param array<Node\AttributeGroup> $groups */
    private static function attributes(array $groups, string $after): string
    {
        $write = static fn (Node\Attribute $one) => self::name($one->name) . ($one->args === [] ? '' : '(' . self::arguments($one->args) . ')');
        return implode('', array_map(static fn (Node\AttributeGroup $group) => '#[' . implode(', ', array_map($write, $group->attrs)) . "]{$after}", $groups));
    }

    /** @param array<Node\Param> $params */
    private static function parameters(array $params, int $indent): string
    {
        return implode(', ', array_map(static fn (Node\Param $param) => self::attributes($param->attrGroups, ' ') . self::visibility($param->flags) . self::modifiers($param->flags, [Modifiers::FINAL => 'final', Modifiers::READONLY => 'readonly'])
            . ($param->type === null ? '' : self::type($param->type) . ' ') . ($param->byRef ? '&' : '') . ($param->variadic ? '...' : '') . self::expression($param->var, 0)
            . ($param->default === null ? '' : ' = ' . self::expression($param->default, 0, $indent)) . self::hooks($param->hooks, $indent), $params));
    }

    /** @param array<Node\PropertyHook> $hooks */
    private static function hooks(array $hooks, int $indent): string
    {
        if ($hooks === []) {
            return '';
        }
        $space = str_repeat('    ', $indent + 1);
        $texts = array_map(static fn (Node\PropertyHook $hook) => self::modifiers($hook->flags, [Modifiers::FINAL => 'final']) . ($hook->byRef ? '&' : '') . $hook->name . match (true) {
            $hook->body === null => ';',
            $hook->body instanceof Expr => ' => ' . self::expression($hook->body, 0, $indent + 1) . ';',
            default => " {\n" . self::statements($hook->body, $indent + 2) . "{$space}}",
        }, $hooks);
        return " {\n{$space}" . implode("\n{$space}", $texts) . "\n" . str_repeat('    ', $indent) . '}';
    }

    private static function text(string $text): string
    {
        return preg_match('/[\x00-\x1F]/', $text) === 1 ? '"' . self::escape($text, '"') . '"' : "'" . addcslashes($text, "'\\") . "'";
    }

    private static function escape(string $text, string $quote): string
    {
        return (string) preg_replace_callback('/[\x00-\x1F$\\\\' . $quote . ']/', static fn (array $match) => match ($match[0]) {
            "\n" => '\n',
            "\r" => '\r',
            "\t" => '\t',
            "\f" => '\f',
            "\v" => '\v',
            "\e" => '\e',
            '$', '\\', $quote => "\\{$match[0]}",
            default => sprintf('\0%o%o', intdiv(ord($match[0]), 8), ord($match[0]) % 8),
        }, $text);
    }

    private static function operation(string $operator, Expr $left, Expr $right, int $priority, int $indent): string
    {
        [$own, $first, $second] = self::OPERATORS[$operator] ?? [90, 91, 90];
        $sign = ['and' => '&&', 'or' => '||', '<>' => '!='][$operator] ?? $operator;
        $text = self::expression($left, $first, $indent) . " {$sign} " . self::expression($right, $second, $indent);
        return $priority > $own ? "({$text})" : $text;
    }

    private static function prefix(string $sign, Expr $value, int $priority, int $indent, int $own = 240): string
    {
        $text = $sign . self::expression($value, $own + 1, $indent);
        return $priority > $own ? "({$text})" : $text;
    }

    private static function postfix(string $sign, Expr $value, int $priority): string
    {
        $text = self::expression($value, 241) . $sign;
        return $priority > 240 ? "({$text})" : $text;
    }

    /** Whether the code has an opening parenthesis right before this. */
    private static function isInParentheses(Expr $e): bool
    {
        return self::$source !== null && $e->getStartFilePos() > 0 && str_ends_with(rtrim(substr(self::$source, 0, $e->getStartFilePos())), '(') && str_starts_with(ltrim(substr(self::$source, $e->getEndFilePos() + 1)), ')')
            && preg_match('/[\w\x80-\xff\])}]\s*\(\s*$/', substr(self::$source, 0, $e->getStartFilePos())) !== 1;
    }

    /** @param array<?Node\ArrayItem> $items */
    private static function items(array $items, int $indent): string
    {
        return '[' . implode(', ', array_map(static fn (?Node\ArrayItem $item) => $item === null ? '' : ($item->key === null ? '' : self::expression($item->key, 80, $indent) . ' => ') . ($item->byRef ? '&' : '') . ($item->unpack ? '...' : '') . self::expression($item->value, $item->unpack ? 20 : 80, $indent), $items)) . ']';
    }

    private static function expression(Node $e, int $priority, int $indent = 0): string
    {
        if ($e instanceof BinaryOp) {
            return self::operation(strtolower($e->getOperatorSigil()), $e->left, $e->right, $priority, $indent);
        }
        if ($e instanceof AssignOp) {
            $sign = explode(' ', (new \PhpParser\PrettyPrinter\Standard())->prettyPrintExpr(new $e(new Expr\Variable('a'), new Expr\Variable('b'))))[1];
            return self::operation($sign, $e->var, $e->expr, $priority, $indent);
        }
        return match ($e::class) {
            Expr\Variable::class => '$' . self::member($e->name),
            Scalar\Int_::class => (string) $e->value,
            Scalar\Float_::class => str_contains($text = (string) $e->value, '.') || !ctype_digit($text) ? $text : "{$text}.0",
            Scalar\String_::class => self::text($e->value),
            Scalar\InterpolatedString::class => '"' . self::interpolated($e->parts, '"', $indent) . '"',
            Expr\ShellExec::class => '`' . self::interpolated($e->parts, '`', $indent) . '`',
            Expr\ConstFetch::class => self::$compiled === null ? self::name($e->name) : ltrim(self::name($e->name), '\\'),
            Expr\ClassConstFetch::class => (self::$compiled !== null && $e->class instanceof Node\Name ? self::nameOfClass($e->class) : self::name($e->class)) . '::' . ($e->name instanceof Node\Identifier ? $e->name : ($e->name instanceof Scalar\String_ && strcasecmp($e->name->value, 'class') !== 0 && preg_match('/^[a-zA-Z_\x7f-\xff][\w\x7f-\xff]*$/', $e->name->value) === 1 ? $e->name->value : '{' . self::expression($e->name, 0, $indent) . '}')),
            Expr\Array_::class, Expr\List_::class => self::items($e->items, $indent),
            Expr\ArrayDimFetch::class => self::expression($e->var, 260, $indent) . '[' . ($e->dim === null ? '' : self::expression($e->dim, 0, $indent)) . ']',
            Expr\PropertyFetch::class => self::expression($e->var, 0, $indent) . '->' . self::member($e->name),
            Expr\NullsafePropertyFetch::class => self::expression($e->var, 0, $indent) . '?->' . self::member($e->name),
            Expr\StaticPropertyFetch::class => self::name($e->class) . '::$' . self::member($e->name),
            Expr\FuncCall::class => match (true) {
                PHP_VERSION_ID < 80500 && ($e->name instanceof Expr\Closure || $e->name instanceof Expr\ArrowFunction) => self::expression($e->name, 0, $indent),
                $e->name instanceof Expr\ArrowFunction && self::$compiled === null && self::isInParentheses($e->name) => self::expression($e->name, 0, $indent),
                $e->name instanceof Expr\Closure || $e->name instanceof Expr\ArrowFunction => '(' . self::expression($e->name, 0, $indent) . ')',
                $e->name instanceof Node\Name && in_array($e->name->toLowerString(), ['clone', 'exit', 'die'], true) => '\\' . ($e->name->toLowerString() === 'clone' ? 'clone' : 'exit'),
                default => self::name($e->name),
            } . '(' . self::arguments($e->args) . ')',
            Expr\MethodCall::class => self::expression($e->var, 0, $indent) . '->' . self::member($e->name) . '(' . self::arguments($e->args) . ')',
            Expr\NullsafeMethodCall::class => self::expression($e->var, 0, $indent) . '?->' . self::member($e->name) . '(' . self::arguments($e->args) . ')',
            Expr\StaticCall::class => self::name($e->class) . '::' . self::member($e->name) . '(' . self::arguments($e->args) . ')',
            Expr\New_::class => $e->class instanceof Stmt\Class_
                ? 'new ' . self::attributes($e->class->attrGroups, ' ') . ($e->class->isReadonly() ? 'readonly ' : '') . 'class' . ($e->args === [] ? '' : '(' . self::arguments($e->args) . ')') . self::body($e->class, $indent)
                : 'new ' . self::name($e->class) . '(' . self::arguments($e->args) . ')',
            Expr\Clone_::class => PHP_VERSION_ID >= 80500 ? '\clone(' . self::expression($e->expr, 20, $indent) . ')' : self::prefix('clone ', $e->expr, $priority, $indent),
            Expr\Exit_::class => PHP_VERSION_ID >= 80400 ? '\exit(' . ($e->expr === null ? '' : self::expression($e->expr, 20, $indent)) . ')' : 'exit' . ($e->expr === null ? '' : '(' . self::expression($e->expr, 0, $indent) . ')'),
            Expr\Instanceof_::class => self::expression($e->expr, 0, $indent) . ' instanceof ' . self::name($e->class),
            Expr\Isset_::class => count($e->vars) > 1 && $priority > 130 ? '(' . self::checks($e->vars, $indent) . ')' : self::checks($e->vars, $indent),
            Expr\Empty_::class => 'empty(' . self::expression($e->expr, 0, $indent) . ')',
            Expr\Eval_::class => 'eval(' . self::expression($e->expr, 0, $indent) . ')',
            Expr\Include_::class => [1 => 'include', 'include_once', 'require', 'require_once'][$e->type] . '(' . self::expression($e->expr, 0, $indent) . ')',
            Expr\Print_::class => self::prefix('print ', $e->expr, $priority, $indent, 60),
            Expr\Throw_::class => 'throw ' . self::expression($e->expr, 0, $indent),
            Expr\Yield_::class => ($priority > 70 ? '(' : '') . 'yield ' . ($e->key === null ? '' : self::expression($e->key, 70, $indent) . ' => ') . ($e->value === null ? '' : self::expression($e->value, 70, $indent)) . ($priority > 70 ? ')' : ''),
            Expr\YieldFrom::class => self::prefix('yield from ', $e->expr, $priority, $indent, 85),
            Expr\BooleanNot::class => self::prefix('!', $e->expr, $priority, $indent),
            Expr\BitwiseNot::class => self::prefix('~', $e->expr, $priority, $indent),
            Expr\UnaryMinus::class => self::prefix('-', $e->expr, $priority, $indent),
            Expr\UnaryPlus::class => self::prefix('+', $e->expr, $priority, $indent),
            Expr\ErrorSuppress::class => self::prefix('@', $e->expr, $priority, $indent),
            Expr\PreInc::class => self::prefix('++', $e->var, $priority, $indent),
            Expr\PreDec::class => self::prefix('--', $e->var, $priority, $indent),
            Expr\PostInc::class => self::postfix('++', $e->var, $priority),
            Expr\PostDec::class => self::postfix('--', $e->var, $priority),
            Expr\Cast\Int_::class => self::prefix('(int)', $e->expr, $priority, $indent),
            Expr\Cast\Double::class => self::prefix(PHP_VERSION_ID >= 80500 ? '(float)' : '(double)', $e->expr, $priority, $indent),
            Expr\Cast\String_::class => self::prefix('(string)', $e->expr, $priority, $indent),
            Expr\Cast\Bool_::class => self::prefix('(bool)', $e->expr, $priority, $indent),
            Expr\Cast\Array_::class => self::prefix('(array)', $e->expr, $priority, $indent),
            Expr\Cast\Object_::class => self::prefix('(object)', $e->expr, $priority, $indent),
            Expr\Cast\Void_::class => self::prefix('(void)', $e->expr, $priority, $indent),
            Expr\Assign::class => self::operation('=', $e->var, $e->expr, $priority, $indent),
            Expr\AssignRef::class => self::operation('=&', $e->var, $e->expr, $priority, $indent),
            Expr\Ternary::class => ($priority > 100 ? '(' : '') . self::expression($e->cond, 100, $indent) . ($e->if === null ? ' ?: ' : ' ? ' . self::expression($e->if, 101, $indent) . ' : ') . self::expression($e->else, 101, $indent) . ($priority > 100 ? ')' : ''),
            Expr\Match_::class => 'match (' . self::expression($e->cond, 0, $indent) . ") {\n" . implode('', array_map(static fn (Node\MatchArm $arm) => str_repeat('    ', $indent + 1)
                . ($arm->conds === null ? 'default' : implode(', ', array_map(static fn (Expr $one) => self::expression($one, 0, $indent + 1), $arm->conds))) . ' => ' . self::expression($arm->body, 0) . ",\n", $e->arms)) . str_repeat('    ', $indent) . '}',
            Expr\Closure::class => self::$compiled !== null ? (self::$compiled)($e) : self::attributes($e->attrGroups, ' ') . ($e->static ? 'static ' : '') . 'function ' . ($e->byRef ? '&' : '') . '(' . self::parameters($e->params, $indent) . ')'
                . ($e->uses === [] ? '' : ' use(' . implode(', ', array_map(static fn (Node\ClosureUse $use) => ($use->byRef ? '&' : '') . '$' . self::member($use->var->name), $e->uses)) . ')')
                . ($e->returnType === null ? '' : ': ' . self::type($e->returnType)) . " {\n" . self::statements($e->stmts, $indent + 1) . str_repeat('    ', $indent) . '}',
            Expr\ArrowFunction::class => self::$compiled !== null ? (self::$compiled)($e) : self::inParentheses($e, self::attributes($e->attrGroups, ' ') . ($e->static ? 'static ' : '') . 'fn' . ($e->byRef ? '&' : '') . '(' . self::parameters($e->params, $indent) . ')' . ($e->returnType === null ? '' : ': ' . self::type($e->returnType)) . ' => ' . self::expression($e->expr, 0, $indent)),
            default => $e instanceof Scalar\MagicConst && $e->getName() !== '' ? $e->getName() : throw new \UnexpectedValueException(),
        };
    }

    private static function inParentheses(Expr\ArrowFunction $e, string $text): string
    {
        return self::isInParentheses($e) ? "({$text})" : $text;
    }

    /** @param array<Expr> $vars */
    private static function checks(array $vars, int $indent): string
    {
        return implode(' && ', array_map(static fn (Expr $var) => 'isset(' . self::expression($var, 0, $indent) . ')', $vars));
    }

    /** @param array<Node> $parts */
    private static function interpolated(array $parts, string $quote, int $indent): string
    {
        $text = '';
        $parts = array_values($parts);
        foreach ($parts as $index => $part) {
            $next = $parts[$index + 1] ?? null;
            $text .= match (true) {
                $part instanceof Node\InterpolatedStringPart => self::escape($part->value, $quote),
                PHP_VERSION_ID < 80600 && $part instanceof Expr\Variable && ((is_string($part->name) || $part->name instanceof Scalar\String_)) && !($next instanceof Node\InterpolatedStringPart && preg_match('/^[\[\w\x7f-\xff]/', $next->value) === 1) => self::expression($part, 0, $indent),
                default => '{' . self::expression($part, 0, $indent) . '}',
            };
        }
        return $text;
    }

    /** What follows the name of a class. */
    private static function body(Stmt\ClassLike $class, int $indent): string
    {
        $parents = $class instanceof Stmt\Interface_ ? $class->extends : [];
        $interfaces = $class instanceof Stmt\Class_ || $class instanceof Stmt\Enum_ ? $class->implements : [];
        return ($class instanceof Stmt\Class_ && $class->extends !== null ? ' extends ' . self::name($class->extends) : '') . ($parents === [] ? '' : ' extends ' . self::names($parents)) . ($interfaces === [] ? '' : ' implements ' . self::names($interfaces))
            . " {\n" . self::statements($class->stmts, $indent + 1) . str_repeat('    ', $indent) . '}';
    }

    /** @param array<Node> $statements */
    private static function statements(array $statements, int $indent): string
    {
        $text = '';
        $space = str_repeat('    ', $indent);
        foreach ($statements as $statement) {
            foreach (self::parts($statement) as $one) {
                $text .= $space . self::statement($one, $indent) . (self::isClosed($one) ? '' : ';') . "\n";
            }
        }
        return $text;
    }

    /** @return list<Node> the statements that PHP makes of one */
    private static function parts(Node $n): array
    {
        return match (true) {
            $n instanceof Stmt\Nop => [],
            $n instanceof Stmt\Block => array_merge(...array_map(self::parts(...), array_values($n->stmts))),
            $n instanceof Stmt\Echo_ => array_map(static fn (Expr $expr) => new Stmt\Echo_([$expr]), array_values($n->exprs)),
            $n instanceof Stmt\Unset_ => array_map(static fn (Expr $var) => new Stmt\Unset_([$var]), array_values($n->vars)),
            $n instanceof Stmt\Global_ => array_map(static fn (Expr $var) => new Stmt\Global_([$var]), array_values($n->vars)),
            $n instanceof Stmt\Static_ => array_map(static fn (Node\StaticVar $var) => new Stmt\Static_([$var]), array_values($n->vars)),
            default => [$n],
        };
    }

    /** Whether nothing has to follow it. */
    private static function isClosed(Node $n): bool
    {
        return $n instanceof Stmt\Label || $n instanceof Stmt\If_ || $n instanceof Stmt\Switch_ || $n instanceof Stmt\While_ || $n instanceof Stmt\TryCatch || $n instanceof Stmt\For_ || $n instanceof Stmt\Foreach_ || $n instanceof Stmt\Function_
            || $n instanceof Stmt\ClassMethod || $n instanceof Stmt\ClassLike || $n instanceof Stmt\TraitUse || $n instanceof Stmt\Declare_ || ($n instanceof Stmt\Property && $n->hooks !== []);
    }

    /** @param array<Expr> $exprs */
    private static function list(array $exprs, int $indent): string
    {
        return implode(', ', array_map(static fn (Expr $one) => self::expression($one, 20, $indent), $exprs));
    }

    /** @param array<Node\Const_|Node\PropertyItem> $items */
    private static function values(array $items, int $indent): string
    {
        return implode(', ', array_map(static fn (Node $one) => ($one instanceof Node\PropertyItem ? '$' : '') . $one->name . (($value = $one instanceof Node\PropertyItem ? $one->default : $one->value) === null ? '' : ' = ' . self::expression($value, 0, $indent)), $items));
    }

    private static function statement(Node $n, int $indent): string
    {
        $space = str_repeat('    ', $indent);
        $line = "\n{$space}";
        $block = static fn (array $statements, int $more = 1) => " {\n" . self::statements($statements, $indent + $more) . "{$space}}";
        return match ($n::class) {
            Stmt\Expression::class => self::expression($n->expr, 0, $indent),
            Stmt\Return_::class => 'return' . ($n->expr === null ? '' : ' ' . self::expression($n->expr, 0, $indent)),
            Stmt\Echo_::class => 'echo ' . self::expression($n->exprs[0], 0, $indent),
            Stmt\InlineHTML::class => 'echo ' . self::text($n->value),
            Stmt\Unset_::class => 'unset(' . self::expression($n->vars[0], 0, $indent) . ')',
            Stmt\Global_::class => 'global ' . self::expression($n->vars[0], 0, $indent),
            Stmt\Static_::class => 'static ' . self::expression($n->vars[0]->var, 0) . ($n->vars[0]->default === null ? '' : ' = ' . self::expression($n->vars[0]->default, 0, $indent)),
            Stmt\Break_::class, Stmt\Continue_::class => ($n instanceof Stmt\Break_ ? 'break' : 'continue') . ($n->num === null ? '' : ' ' . self::expression($n->num, 0, $indent)),
            Stmt\Goto_::class => "goto {$n->name}",
            Stmt\Label::class => "{$n->name}:",
            Stmt\If_::class => self::condition($n, $indent),
            Stmt\While_::class => 'while (' . self::expression($n->cond, 0, $indent) . ')' . $block($n->stmts),
            Stmt\Do_::class => 'do' . $block($n->stmts) . ' while (' . self::expression($n->cond, 0, $indent) . ')',
            Stmt\For_::class => 'for (' . self::list($n->init, $indent) . ';' . ($n->cond === [] ? '' : ' ' . self::list($n->cond, $indent)) . ';' . ($n->loop === [] ? '' : ' ' . self::list($n->loop, $indent)) . ')' . $block($n->stmts),
            Stmt\Foreach_::class => 'foreach (' . self::expression($n->expr, 0, $indent) . ' as ' . ($n->keyVar === null ? '' : self::expression($n->keyVar, 0, $indent) . ' => ') . ($n->byRef ? '&' : '') . self::expression($n->valueVar, 0, $indent) . ')' . $block($n->stmts),
            Stmt\Switch_::class => 'switch (' . self::expression($n->cond, 0, $indent) . ") {\n" . implode('', array_map(static fn (Stmt\Case_ $case) => "{$space}    " . ($case->cond === null ? 'default' : 'case ' . self::expression($case->cond, 0, $indent + 1)) . ":\n" . self::statements($case->stmts, $indent + 2), $n->cases)) . "{$space}}",
            Stmt\TryCatch::class => 'try' . $block($n->stmts) . implode('', array_map(static fn (Stmt\Catch_ $catch) => ' catch (' . self::names($catch->types, '|') . ($catch->var === null ? '' : ' ' . self::expression($catch->var, 0)) . ')' . $block($catch->stmts), $n->catches)) . ($n->finally === null ? '' : ' finally' . $block($n->finally->stmts)),
            Stmt\Declare_::class => 'declare(' . implode(', ', array_map(static fn (Node\DeclareItem $item) => "{$item->key} = " . self::expression($item->value, 0), $n->declares)) . ')' . ($n->stmts === null ? ';' : $block($n->stmts)),
            Stmt\Const_::class => self::attributes($n->attrGroups, $line) . 'const ' . self::values($n->consts, $indent),
            Stmt\ClassConst::class => self::attributes($n->attrGroups, $line) . self::visibility($n->flags, true) . ($n->isFinal() ? 'final ' : '') . 'const ' . ($n->type === null ? '' : self::type($n->type) . ' ') . self::values($n->consts, $indent),
            Stmt\EnumCase::class => self::attributes($n->attrGroups, $line) . "case {$n->name}" . ($n->expr === null ? '' : ' = ' . self::expression($n->expr, 0, $indent)),
            Stmt\Property::class => self::attributes($n->attrGroups, $line) . self::visibility($n->flags, $n->flags === 0) . self::modifiers($n->flags, [Modifiers::STATIC => 'static', Modifiers::ABSTRACT => 'abstract', Modifiers::FINAL => 'final', Modifiers::READONLY => 'readonly'])
                . ($n->type === null ? '' : self::type($n->type) . ' ') . self::values($n->props, $indent + 1) . self::hooks($n->hooks, $indent),
            Stmt\TraitUse::class => 'use ' . self::names($n->traits) . ($n->adaptations === [] ? ';' : " {\n" . implode('', array_map(static fn (Node $one) => "{$space}    " . self::adaptation($one) . ";\n", $n->adaptations)) . "{$space}}"),
            Stmt\ClassMethod::class => self::attributes($n->attrGroups, $line) . self::visibility($n->flags, true) . self::modifiers($n->flags, [Modifiers::STATIC => 'static', Modifiers::ABSTRACT => 'abstract', Modifiers::FINAL => 'final']) . self::routine($n, $n->stmts, $indent),
            Stmt\Function_::class => self::attributes($n->attrGroups, $line) . self::routine($n, $n->stmts, $indent),
            Stmt\Class_::class => self::attributes($n->attrGroups, $line) . self::modifiers($n->flags, [Modifiers::ABSTRACT => 'abstract', Modifiers::FINAL => 'final', Modifiers::READONLY => 'readonly']) . "class {$n->name}" . self::body($n, $indent) . "\n",
            Stmt\Interface_::class => self::attributes($n->attrGroups, $line) . "interface {$n->name}" . self::body($n, $indent) . "\n",
            Stmt\Trait_::class => self::attributes($n->attrGroups, $line) . "trait {$n->name}" . self::body($n, $indent) . "\n",
            Stmt\Enum_::class => self::attributes($n->attrGroups, $line) . "enum {$n->name}" . ($n->scalarType === null ? '' : ': ' . self::type($n->scalarType)) . self::body($n, $indent) . "\n",
            default => throw new \UnexpectedValueException(),
        };
    }

    /** @param array<Stmt>|null $statements */
    private static function routine(Stmt\ClassMethod|Stmt\Function_ $n, ?array $statements, int $indent): string
    {
        return 'function ' . ($n->byRef ? '&' : '') . $n->name . '(' . self::parameters($n->params, $indent) . ')' . ($n->returnType === null ? '' : ': ' . self::type($n->returnType))
            . ($statements === null ? ";\n" : " {\n" . self::statements($statements, $indent + 1) . str_repeat('    ', $indent) . "}\n");
    }

    private static function adaptation(Node $one): string
    {
        $method = ($one->trait === null ? '' : self::name($one->trait) . '::') . $one->method;
        if ($one instanceof Stmt\TraitUseAdaptation\Precedence) {
            return "{$method} insteadof " . self::names($one->insteadof);
        }
        return "{$method} as" . ($one->newModifier === null ? '' : ' ' . rtrim(self::visibility($one->newModifier))) . ($one->newName === null ? '' : " {$one->newName}");
    }

    private static function condition(Stmt\If_ $n, int $indent): string
    {
        $space = str_repeat('    ', $indent);
        $text = 'if (' . self::expression($n->cond, 0, $indent) . ") {\n" . self::statements($n->stmts, $indent + 1);
        foreach ($n->elseifs as $elseif) {
            $text .= "{$space}} elseif (" . self::expression($elseif->cond, 0, $indent) . ") {\n" . self::statements($elseif->stmts, $indent + 1);
        }
        if ($n->else === null) {
            return "{$text}{$space}}";
        }
        $only = count($n->else->stmts) === 1 ? $n->else->stmts[0] : null;
        if ($only instanceof Stmt\If_ && $only->getEndFilePos() === $n->else->getEndFilePos()) {
            return "{$text}{$space}} else " . self::condition($only, $indent);
        }
        return "{$text}{$space}} else {\n" . self::statements($n->else->stmts, $indent + 1) . "{$space}}";
    }
}
