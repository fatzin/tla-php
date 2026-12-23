<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\Token;

/** What PHP calls deprecated when it reads a file, before any line of it runs. */
final class Deprecations
{
    private const array CASTS = ['integer' => 'int', 'boolean' => 'bool', 'double' => 'float', 'binary' => 'string'];
    private const array PUBLIC = ['__get', '__set', '__isset', '__unset', '__call', '__callstatic', '__tostring', '__debuginfo', '__serialize', '__unserialize', '__set_state', '__invoke', '__sleep', '__wakeup'];

    /**
     * @param array<Stmt> $statements
     * @param array<Token> $tokens
     * @return list<array{string, int, 2?: bool}> each with its line, and whether it is a warning
     */
    public static function find(array $statements, array $tokens, string $file): array
    {
        $found = $first = [];
        $finder = new NodeFinder();
        $unread = array_map(static fn (BinaryOp $node) => $node->right, $finder->find($statements, self::isDecided(...)));
        $isRead = static fn (int $at): bool => array_filter($unread, static fn (Expr $right) => $right->getStartTokenPos() <= $at && $at <= $right->getEndTokenPos()) === [];
        foreach ($tokens as $index => $token) {
            if (PHP_VERSION_ID >= 80200 && $token->id === T_DOLLAR_OPEN_CURLY_BRACES && $isRead($index)) {
                $isName = ($tokens[$index + 1]->id ?? 0) === T_STRING_VARNAME;
                $found[] = [$isName ? 'Using ${var} in strings is deprecated, use {$var} instead' : 'Using ${expr} (variable variables) in strings is deprecated, use {${expr}} instead', $token->line];
            } elseif (PHP_VERSION_ID >= 80500 && preg_match('/^\(\s*(integer|boolean|double|binary)\s*\)$/i', $token->text, $match) === 1 && in_array($token->id, [T_INT_CAST, T_BOOL_CAST, T_DOUBLE_CAST, T_STRING_CAST], true)) {
                $name = strtolower($match[1]);
                $first[] = ["Non-canonical cast ({$name}) is deprecated, use the (" . self::CASTS[$name] . ') cast instead', $token->line];
            }
        }
        $found = [...$first, ...$found]; // PHP says those while it reads the text, before it compiles
        self::$tokens = $tokens;
        self::searchFunctions($statements, '', $file, false, $found);
        self::$tokens = [];
        return $found;
    }

    /** @var array<Token> those of the file that is read */
    private static array $tokens = [];

    /** @param list<array{string, int}> $found */
    private static function checkSyntax(Node $node, array &$found): void
    {
        if ($node instanceof Expr\ShellExec) {
            $found[] = ['The backtick (`) operator is deprecated, use shell_exec() instead', $node->getStartLine()];
        } elseif ($node instanceof Stmt\Case_) {
            $at = $node->cond === null ? $node->getStartTokenPos() : $node->cond->getEndTokenPos();
            do {
                $at++;
            } while (in_array(self::$tokens[$at]->text ?? ':', [')'], true) || (self::$tokens[$at]->isIgnorable() ?? false));
            if ((self::$tokens[$at]->text ?? '') === ';') {
                $found[] = ['Case statements followed by a semicolon (;) are deprecated, use a colon (:) instead', self::$tokens[$at]->line];
            }
        }
    }

    /** Whether the left side of `&&` or `||` decides alone, as in `false && f()`: PHP does not compile the right side then. */
    private static function isDecided(Node $node): bool
    {
        $isAnd = $node instanceof BinaryOp\BooleanAnd || $node instanceof BinaryOp\LogicalAnd;
        if (!$isAnd && !$node instanceof BinaryOp\BooleanOr && !$node instanceof BinaryOp\LogicalOr) {
            return false;
        }
        try {
            return (bool) (new ConstExprEvaluator())->evaluateSilently($node->left) !== $isAnd;
        } catch (ConstExprEvaluationException) {
            return false;
        }
    }

    /** @var array<string, ?string> */
    private static array $ofPhp = [];

    /** What PHP says when its own function or constant is used, or nothing when that is not deprecated. */
    public static function describe(string $name, bool $isFunction): string
    {
        return self::$ofPhp[($isFunction ? 'f ' : 'c ') . $name] ??= self::read($name, $isFunction) ?? '';
    }

    private static function read(string $name, bool $isFunction): ?string
    {
        if (!$isFunction && PHP_VERSION_ID < 80400) {
            // Without \ReflectionConstant the host cannot say it.
            return in_array($name, ['MT_RAND_PHP', 'ASSERT_ACTIVE', 'ASSERT_BAIL', 'ASSERT_CALLBACK', 'ASSERT_EXCEPTION', 'ASSERT_WARNING'], true) ? "Constant {$name} is deprecated" : null;
        }
        if ($isFunction ? !function_exists($name) : !defined($name)) {
            return null;
        }
        $what = $isFunction ? new \ReflectionFunction($name) : new \ReflectionConstant($name);
        if (!$what->isDeprecated()) {
            return null;
        }
        $said = $isFunction || method_exists($what, 'getAttributes') ? ($what->getAttributes()[0] ?? null)?->getArguments() ?? [] : [];
        return ($isFunction ? "Function {$name}()" : "Constant {$name}") . ' is deprecated' . (isset($said['since']) ? " since {$said['since']}" : '') . (isset($said['message']) ? ", {$said['message']}" : '');
    }

    /**
     * @param array<mixed> $nodes
     * @param bool $isFinally whether a return in them leaves a finally block
     * @param list<array{string, int}> $found
     */
    private static function searchFunctions(array $nodes, string $class, string $place, bool $isFinally, array &$found): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                self::searchFunctions($node, $class, $place, $isFinally, $found);
            }
            if (!$node instanceof Node) {
                continue;
            }
            PHP_VERSION_ID >= 80500 && self::checkSyntax($node, $found);
            $name = null;
            if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                $name = $node instanceof Stmt\ClassMethod ? "{$class}::{$node->name}" : ($node instanceof Stmt\Function_ ? $node->namespacedName?->toString() ?? $node->name->toString() : (PHP_VERSION_ID < 80400 ? '{closure}' : "{closure:{$place}:{$node->getStartLine()}}"));
                self::checkParameters($node->params, $name, $found);
                if ($node instanceof Stmt\ClassMethod && !$node->isPublic() && in_array($node->name->toLowerString(), self::PUBLIC, true)) {
                    $found[] = ["The magic method {$name}() must have public visibility", $node->getStartLine(), true];
                }
            }
            $inside = $node instanceof Stmt\ClassLike ? $node->namespacedName?->toString() ?? 'class@anonymous' : $class;
            foreach (self::isDecided($node) ? ['left'] : $node->getSubNodeNames() as $sub) {
                $child = $node->{$sub};
                if (is_array($child) || $child instanceof Node) {
                    self::searchFunctions(is_array($child) ? $child : [$child], $inside, isset($name) ? $name . (str_ends_with($name, '}') ? '' : '()') : $place, $node instanceof Stmt\Finally_ || ($isFinally && $name === null && !$node instanceof Stmt\ClassLike), $found);
                }
            }
            if (PHP_VERSION_ID >= 80600 && $isFinally && $node instanceof Stmt\Return_) {
                $found[] = ['Returning from a finally block is deprecated', $node->getStartLine()];
            }
        }
    }

    /**
     * @param array<Node\Param> $params
     * @param list<array{string, int}> $found
     */
    private static function checkParameters(array $params, string $function, array &$found): void
    {
        $required = null;
        foreach (array_reverse($params) as $param) {
            $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '';
            $isNull = $param->default instanceof Expr\ConstFetch && $param->default->name->toLowerString() === 'null';
            $own = [];
            if ($param->default === null) {
                $required = $param->variadic ? $required : $name;
            } elseif ($required !== null && (!$isNull || $param->type === null || self::allowsNull($param->type))) {
                // One with a type that only its null default makes nullable is as it was written before there were nullable types.
                $own[] = [(PHP_VERSION_ID < 80400 ? '' : "{$function}(): ") . "Optional parameter \${$name} declared before required parameter \${$required} is implicitly treated as a required parameter", $param->getStartLine()];
            }
            if (PHP_VERSION_ID >= 80400 && $isNull && $param->type !== null && !self::allowsNull($param->type)) {
                $own[] = ["{$function}(): Implicitly marking parameter \${$name} as nullable is deprecated, the explicit nullable type must be used instead", $param->getStartLine()];
            }
            $all = [...$own, ...$all ?? []];
        }
        array_push($found, ...$all ?? []);
    }

    private static function allowsNull(Node $type): bool
    {
        return $type instanceof Node\NullableType || ($type instanceof Node\Identifier && in_array($type->toLowerString(), ['null', 'mixed'], true))
            || ($type instanceof Node\UnionType && array_filter($type->types, self::allowsNull(...)) !== []);
    }
}
