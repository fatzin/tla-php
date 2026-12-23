<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use TlaPhp\Value\IntValue;

/**
 * Translates method bodies to TLA+.
 *
 * It follows every path of the code symbolically, in continuation-passing
 * style: each function receives what comes next as a closure and returns the
 * tree for everything from there on. A path ends where the method returns or
 * throws, so guards, early returns and effects in the middle of an expression
 * need no special case. Paths that meet again share a LET definition whose
 * parameters are the variables that differ (see join).
 *
 * Whatever PHP would do with a warning that TLA+ cannot follow, such as
 * reading an undefined array key, becomes an Assert that stops the checker
 * with the PHP line (see stop). Whatever is not known to be exact is refused
 * with a PhpSourceError.
 */
final class Compiler
{
    /** Iterations of a `for` or `while` before the checker gives up on it. */
    private const int MAX_ITERATIONS = 1000;
    private const int MAX_WORK = 50000;

    /** @var array<string, true> helper operators the module has to define */
    public array $helpers = [];
    /** @var array<string, array{string, ClassInfo}> enums whose backing values are used: name of the operator, enum */
    public array $enumValues = [];
    /** @var array<string, array{string, int}> every string PHP may see, and where */
    private array $strings = [];
    /** @var array{string, string, int}|null why numeric strings would be translated wrong, and where */
    private ?array $numericStrings = null;
    /** @var list<string> */
    public array $notes = [];

    /** Grows when a path throws or stops, to tell whether an expression can. */
    private int $exits = 0;
    /** How many places of the method compiled last stop the checker. */
    public int $stops = 0;
    private int $work = 0;
    /** @var list<string> the methods and constants being translated, to refuse recursion */
    private array $stack = [];

    /** What stands for the object as it was before a step, in a rule about steps. */
    public const string BEFORE = '"$before"';
    /** @var array<string, Term> the properties of that object */
    public array $before = [];

    public function __construct(private readonly SourceReader $sources, private readonly Names $names)
    {
    }

    /**
     * Translates a method's body.
     *
     * @param Env $env with the parameters and the properties
     * @param \Closure(?Term, Env, int): Tree $onReturn
     * @param \Closure(string, Env, int, string): Tree $onThrow
     */
    public function compile(MethodInfo $method, Env $env, \Closure $onReturn, \Closure $onThrow): Tree
    {
        $this->work = 0;
        $this->stops = 0;
        $this->stack = [];
        $this->names->startDefinition();
        foreach ($env->locals as $term) {
            $this->names->addLocal($term->text);
        }
        $this_ = $method->node->isStatic() ? null : new Term('"$this"', Type::of(Kind::This));
        return $this->body($method, $this_, $env, $onReturn, $onThrow)->simplify();
    }

    /** A constant expression: a default, a class constant, an argument of an attribute. */
    public function constant(Expr $expr, ClassInfo $class): Term
    {
        $fail = static fn () => throw new PhpSourceError('This constant expression is not supported: ' . self::show($expr), $class->file, $expr->getStartLine());
        return $this->straight($expr, new Env(), new Frame($class, null, null, $fail, $fail)) ?? $fail();
    }

    /** Checks a constant against the type it is stored in. */
    public function constantOf(Expr $expr, Type $type, ClassInfo $class, string $subject): Term
    {
        $term = $this->constant($expr, $class);
        if (!$type->accepts($term->type) || ($term->type->nullable && !$type->nullable)) {
            throw new PhpSourceError("{$subject} is {$type}, but gets " . self::show($expr) . " ({$term->type})", $class->file, $expr->getStartLine());
        }
        return $term->withType($type->withNullable($term->type->nullable));
    }

    /** Records a string that reaches the program from outside its code. */
    public function addString(string $value, string $file, int $line): string
    {
        if (preg_match('/[^\P{C}\t\n\r\f]/u', $value) !== 0) {
            throw new PhpSourceError('Strings with control characters or that are not UTF-8 are not supported', $file, $line);
        }
        $this->strings[$value] ??= [$file, $line];
        return Tla::string($value);
    }

    /**
     * PHP turns the array key "5" into 5 and finds "1" == "01" true. Every
     * string of the model is known, so this only has to refuse numeric ones.
     */
    public function checkStrings(): void
    {
        if ($this->numericStrings === null) {
            return;
        }
        [$reason, $file, $line] = $this->numericStrings;
        foreach ($this->strings as $value => [$where, $at]) {
            if (is_numeric($value)) {
                throw new PhpSourceError("{$reason}, and the string \"{$value}\" at " . basename($where) . ":{$at} is numeric", $file, $line);
            }
        }
    }

    public function error(string $reason, int $line, Frame $frame): PhpSourceError
    {
        return new PhpSourceError($reason, $frame->class->file, $line);
    }

    private function unsupported(Node $node, Frame $frame, string $hint = ''): PhpSourceError
    {
        return $this->error('Not supported: `' . self::show($node) . '`' . ($hint === '' ? '' : ". {$hint}"), $node->getStartLine(), $frame);
    }

    private static function show(Node $node): string
    {
        $printer = new Standard();
        $text = $node instanceof Expr ? $printer->prettyPrintExpr($node) : $printer->prettyPrint([$node]);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        return preg_match('/^(.{67}).{4}/us', $text, $match) === 1 ? $match[1] . '...' : $text;
    }

    private function helper(string $name): string
    {
        foreach (Tla::HELPERS[$name][0] as $needed) {
            $this->helper($needed);
        }
        $this->helpers[$name] = true;
        return $name;
    }

    // Paths

    /** Ends the path by stopping the checker: PHP goes on here in a way the model does not follow. */
    private function stop(string $reason, int $line, Frame $frame): Tree
    {
        $this->exits++;
        $this->stops++;
        return Tree::leaf('Assert(FALSE, ' . Tla::string(basename($frame->class->file) . ":{$line}: {$reason}") . ')');
    }

    private function throwing(string $class, Env $env, int $line, Frame $frame): Tree
    {
        $this->exits++;
        return ($frame->onThrow)($class, $env, $line, $frame->class->file);
    }

    /**
     * @param \Closure(Env): Tree $then
     * @param \Closure(Env): Tree $else
     */
    private function branch(Term $condition, Env $env, \Closure $then, \Closure $else): Tree
    {
        $isTrue = $condition->text === 'TRUE';
        $isFalse = $condition->text === 'FALSE';
        foreach ($condition->whenTrue as $fact => $value) {
            $isFalse = $isFalse || (!$isTrue && isset($env->facts[$fact]) && $env->facts[$fact] !== $value);
        }
        foreach ($condition->whenFalse as $fact => $value) {
            $isTrue = $isTrue || (!$isFalse && isset($env->facts[$fact]) && $env->facts[$fact] !== $value);
        }
        return match (true) {
            $isTrue => $then($env),
            $isFalse => $else($env),
            default => new Branch($condition->text, $then($env->withFacts($condition->whenTrue)), $else($env->withFacts($condition->whenFalse))),
        };
    }

    /** Gives a value a name, unless it is as short as one. */
    private function bind(string $hint, Term $term, \Closure $k): Tree
    {
        if (Tla::isAtom($term->text)) {
            return $k($term);
        }
        $name = $this->names->addLocal($hint);
        return new LetTree($name, [], Tree::leaf($term->text), $k(new Term($name, $term->type, [...$term->whenTrue, $name => true], [...$term->whenFalse, $name => false])));
    }

    /**
     * Goes on from the paths of `$tree` that ended in holes. One path goes on
     * in place. Several share what comes next, as a definition whose parameters
     * are the variables with different values on each path.
     *
     * @param list<Hole> $holes
     * @param Env $base what is known before the paths part; its names are in scope in the shared part
     * @param \Closure(Env, ?Term): Tree $k
     */
    private function join(Tree $tree, array $holes, Env $base, \Closure $k): Tree
    {
        if ($holes === []) {
            return $tree;
        }
        if (count($holes) === 1) {
            $holes[0]->target = $k($holes[0]->env, $holes[0]->result);
            return $tree;
        }
        $parameters = [];
        $merge = function (string $name, array $terms, ?Term $before) use (&$parameters): ?Term {
            $type = null;
            $isSame = true;
            foreach ($terms as $term) {
                if ($term === null) {
                    return null;
                }
                $type = $type === null ? $term->type : $type->join($term->type);
                if ($type === null) {
                    return null;
                }
                $isSame = $isSame && $term->text === $terms[0]->text;
            }
            $text = $terms[0]->text;
            if ($isSame && ($text === $before?->text || preg_match('/^(-?\d+|".*"|TRUE|FALSE|null|<<>>)$/s', $text) === 1)) {
                return new Term($text, $type, [$text => true], [$text => false]);
            }
            $parameter = $this->names->addLocal($name);
            $parameters[$parameter] = array_map(static fn (Term $term) => $term->text, $terms);
            return new Term($parameter, $type, [$parameter => true], [$parameter => false]);
        };
        $merged = ['locals' => [], 'properties' => []];
        foreach (['properties', 'locals'] as $scope) {
            $names = array_keys(array_merge(...array_map(static fn (Hole $hole) => $hole->env->{$scope}, $holes)));
            foreach ($names as $name) {
                $term = $merge((string) $name, array_map(static fn (Hole $hole) => $hole->env->{$scope}[$name] ?? null, $holes), $base->{$scope}[$name] ?? null);
                if ($term !== null) {
                    $merged[$scope][$name] = $term;
                }
            }
        }
        $result = $holes[0]->result === null ? null : $merge('result', array_map(static fn (Hole $hole) => $hole->result, $holes), null);
        $rest = fn (): Tree => $k(new Env($merged['locals'], $merged['properties'], $base->facts), $result);

        if ($parameters !== [] && count($parameters) <= 2 && self::isPlain($tree, $holes)) {
            $values = [];
            foreach ($parameters as $texts) {
                $values[] = self::fill($tree, $holes, $texts);
            }
            $body = $rest();
            foreach (array_reverse(array_keys($parameters)) as $index => $parameter) {
                $body = new LetTree($parameter, [], $values[count($values) - 1 - $index], $body);
            }
            return $body;
        }
        $name = $this->names->addLocal('rest');
        foreach ($holes as $index => $hole) {
            $arguments = array_map(static fn (array $texts) => $texts[$index], array_values($parameters));
            $hole->target = Tree::leaf($name . ($arguments === [] ? '' : '(' . implode(', ', $arguments) . ')'));
        }
        return new LetTree($name, array_keys($parameters), $rest(), $tree);
    }

    /**
     * Whether the tree only decides between these holes. It may also have holes
     * that something further out goes on from, such as the `else` of an `if`.
     *
     * @param list<Hole> $holes
     */
    private static function isPlain(Tree $tree, array $holes): bool
    {
        return match (true) {
            $tree instanceof Hole => in_array($tree, $holes, true),
            $tree instanceof Branch => self::isPlain($tree->then, $holes) && self::isPlain($tree->else, $holes),
            default => false,
        };
    }

    /**
     * @param list<Hole> $holes
     * @param list<string> $texts one for each hole
     */
    private static function fill(Tree $tree, array $holes, array $texts): Tree
    {
        if ($tree instanceof Branch) {
            $then = self::fill($tree->then, $holes, $texts);
            $else = self::fill($tree->else, $holes, $texts);
            return $then instanceof Leaf && $else instanceof Leaf && $then->text === $else->text ? $then : new Branch($tree->condition, $then, $else);
        }
        $index = array_search($tree, $holes, true);
        return Tree::leaf($texts[$index === false ? throw new \LogicException('A path of the translation belongs elsewhere') : $index]);
    }

    /**
     * Goes on with the value some code gives, on whichever path. When nothing
     * else happens there, the value is one expression.
     *
     * @param \Closure(\Closure(Term, Env): Tree): Tree $build
     * @param \Closure(Term, Env): Tree $k
     */
    private function choose(\Closure $build, Env $env, int $line, Frame $frame, \Closure $k): Tree
    {
        $holes = [];
        $exits = $this->exits;
        $tree = $build(static function (Term $term, Env $env) use (&$holes): Tree {
            return $holes[] = new Hole($env, $term);
        });
        if ($holes === []) {
            return $tree;
        }
        if ($tree === $holes[0]) {
            return $k($holes[0]->result, $holes[0]->env);
        }
        $type = $holes[0]->result->type;
        foreach ($holes as $hole) {
            $type = $type->join($hole->result->type)
                ?? throw $this->error("This value is {$type} on one path and {$hole->result->type} on another", $line, $frame);
        }
        $isPure = $this->exits === $exits && array_filter($holes, static fn (Hole $hole) => !$hole->env->equals($env)) === [];
        if ($isPure) {
            foreach ($holes as $hole) {
                $hole->target = Tree::leaf($hole->result->text);
            }
            $text = $tree->simplify()->toInline();
            return $k(new Term($text, $type, [$text => true], [$text => false]), $env);
        }
        return $this->join($tree, $holes, $env, static fn (Env $env, ?Term $result) => $k($result ?? throw new \LogicException('A path has no value'), $env));
    }

    /** The value of an expression that cannot throw, stop or change anything, or null when it may. */
    private function straight(Expr $expr, Env $env, Frame $frame): ?Term
    {
        $names = $this->names->save();
        $marker = Tree::leaf('');
        $found = null;
        $after = $env;
        $tree = $this->eval($expr, $env, $frame, static function (Term $term, Env $env) use (&$found, &$after, $marker): Tree {
            $found = $term;
            $after = $env;
            return $marker;
        });
        if ($tree === $marker && $after->equals($env)) {
            return $found;
        }
        $this->names->restore($names);
        return null;
    }

    // Statements

    /**
     * @param array<Stmt> $statements
     * @param \Closure(Env): Tree $k
     */
    private function statements(array $statements, Env $env, Frame $frame, \Closure $k): Tree
    {
        if ($statements === []) {
            return $k($env);
        }
        $statement = array_shift($statements);
        if (++$this->work > self::MAX_WORK) {
            throw $this->error('This method has too many paths to translate; split it, or simplify its conditions', $statement->getStartLine(), $frame);
        }
        return $this->statement($statement, $env, $frame, fn (Env $env) => $this->statements($statements, $env, $frame, $k));
    }

    /** @param \Closure(Env): Tree $k */
    private function statement(Stmt $node, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $node->getStartLine();
        return match (true) {
            $node instanceof Stmt\Nop => $k($env),
            $node instanceof Stmt\Block => $this->statements($node->stmts, $env, $frame, $k),
            $node instanceof Stmt\Expression => $this->effect($node->expr, $env, $frame, $k),
            $node instanceof Stmt\Return_ => $node->expr === null
                ? ($frame->onReturn)(null, $env, $line)
                : $this->evalOrPop($node->expr, $env, $frame, fn (Term $term, Env $env) => $frame->returnType === null
                    ? ($frame->onReturn)($term, $env, $line)
                    : $this->convert($term, $frame->returnType, 'the result', $line, $env, $frame, static fn (Term $term) => ($frame->onReturn)($term, $env, $line))),
            $node instanceof Stmt\If_ => $this->if($node, $env, $frame, $k),
            $node instanceof Stmt\Foreach_ => $this->foreach($node, $env, $frame, $k),
            $node instanceof Stmt\For_ => $this->for($node, $env, $frame, $k),
            $node instanceof Stmt\While_ => $this->while($node, $env, $frame, $k),
            $node instanceof Stmt\Break_, $node instanceof Stmt\Continue_ => $this->leave($node, $env, $frame),
            $node instanceof Stmt\Unset_ => $this->unset($node->vars, $env, $frame, $k),
            $node instanceof Stmt\Switch_ => throw $this->unsupported($node, $frame, 'switch compares with ==; use match'),
            $node instanceof Stmt\TryCatch => throw $this->unsupported($node, $frame, 'An exception ends the call in the model; it cannot be caught inside the class'),
            default => throw $this->unsupported($node, $frame),
        };
    }

    private function leave(Stmt\Break_|Stmt\Continue_ $node, Env $env, Frame $frame): Tree
    {
        $target = $node instanceof Stmt\Break_ ? $frame->onBreak : $frame->onContinue;
        if ($node->num !== null || $target === null) {
            throw $this->unsupported($node, $frame);
        }
        return $target($env);
    }

    /** @param \Closure(Env): Tree $k */
    private function if(Stmt\If_ $node, Env $env, Frame $frame, \Closure $k): Tree
    {
        $arms = [[$node->cond, $node->stmts]];
        foreach ($node->elseifs as $elseif) {
            $arms[] = [$elseif->cond, $elseif->stmts];
        }
        $holes = [];
        $end = static function (Env $env) use (&$holes): Tree {
            return $holes[] = new Hole($env);
        };
        $build = function (int $index, Env $env) use (&$build, $arms, $node, $frame, $end): Tree {
            if (!isset($arms[$index])) {
                return $this->statements($node->else->stmts ?? [], $env, $frame, $end);
            }
            [$condition, $statements] = $arms[$index];
            return $this->condition(
                $condition,
                $env,
                $frame,
                fn (Env $env) => $this->statements($statements, $env, $frame, $end),
                static fn (Env $env) => $build($index + 1, $env),
            );
        };
        $tree = $build(0, $env);
        $this->refuseHalfInitialized($holes, $node->getStartLine(), $frame);
        return $this->join($tree, $holes, $env, static fn (Env $env) => $k($env));
    }

    /**
     * A readonly property assigned on some paths only may or may not be assigned again after them.
     *
     * @param list<Hole> $holes
     */
    private function refuseHalfInitialized(array $holes, int $line, Frame $frame): void
    {
        foreach ($frame->class->properties as $name => $property) {
            $assigned = count(array_filter($holes, static fn (Hole $hole) => isset($hole->env->properties[$name])));
            if ($property->isReadonly && $assigned > 0 && $assigned < count($holes)) {
                throw $this->error("The readonly property \${$name} is assigned on some paths only", $line, $frame);
            }
        }
    }

    /**
     * A loop as a recursive definition whose parameters are what its iterations change.
     *
     * @param array<string, string> $counters initial values of internal parameters, by name
     * @param \Closure(Env, list<string>, \Closure(Env, list<string>): Tree, \Closure(Env): Tree): Tree $body
     *   receives the internal parameters, how to start another iteration, and how to leave
     * @param \Closure(Env): Tree $k
     */
    private function loop(Assignments $assigned, Env $env, array $counters, int $line, Frame $frame, \Closure $body, \Closure $k): Tree
    {
        $types = [];
        foreach (['locals', 'properties'] as $scope) {
            foreach (array_keys($assigned->{$scope}) as $name) {
                if (isset($env->{$scope}[$name])) {
                    $types[] = [$scope, $name, $env->{$scope}[$name]->type];
                }
            }
        }
        foreach (array_keys($assigned->properties) as $name) {
            if (!isset($env->properties[$name]) && ($frame->class->properties[$name] ?? null)?->isReadonly === true) {
                throw $this->error("The readonly property \${$name} is assigned in a loop", $line, $frame);
            }
        }
        $saved = $this->names->save();
        do {
            $this->names->restore($saved);
            $loop = $this->names->addLocal('loop');
            $internal = array_map($this->names->addLocal(...), array_keys($counters));
            $parameters = $internal;
            $inner = $env;
            foreach ($types as [$scope, $name, $type]) {
                $parameter = $this->names->addLocal((string) $name);
                $parameters[] = $parameter;
                $term = new Term($parameter, $type, [$parameter => true], [$parameter => false]);
                $inner = $scope === 'locals' ? $inner->withLocal((string) $name, $term) : $inner->withProperty((string) $name, $term);
            }
            $widened = false;
            $holes = [];
            $again = function (Env $env, array $counters) use (&$types, &$widened, $loop, $line, $frame): Tree {
                $arguments = $counters;
                foreach ($types as $index => [$scope, $name, $type]) {
                    $term = $env->{$scope}[$name] ?? throw $this->error("\${$name} is not always defined when this loop repeats", $line, $frame);
                    $joined = $type->join($term->type) ?? throw $this->error("\${$name} is {$type} in one iteration of this loop and {$term->type} in another", $line, $frame);
                    if ((string) $joined !== (string) $type) {
                        $types[$index][2] = $joined;
                        $widened = true;
                    }
                    $arguments[] = $term->text;
                }
                return Tree::leaf("{$loop}(" . implode(', ', $arguments) . ')');
            };
            $exit = static function (Env $env) use (&$holes): Tree {
                return $holes[] = new Hole($env);
            };
            $tree = $body($inner, $internal, $again, $exit);
        } while ($widened);
        $arguments = [...array_values($counters), ...array_map(static fn (array $entry) => $env->{$entry[0]}[$entry[1]]->text, $types)];
        $start = Tree::leaf("{$loop}(" . implode(', ', $arguments) . ')');
        return $this->join(new LetTree($loop, $parameters, $tree, $start, true), $holes, $env, static fn (Env $env) => $k($env));
    }

    /** @param \Closure(Env): Tree $k */
    private function foreach(Stmt\Foreach_ $node, Env $env, Frame $frame, \Closure $k): Tree
    {
        $value = $node->valueVar;
        $key = $node->keyVar;
        if ($node->byRef || !$value instanceof Expr\Variable || !is_string($value->name) || ($key !== null && (!$key instanceof Expr\Variable || !is_string($key->name)))) {
            throw $this->unsupported($node, $frame, 'Use foreach ($array as $key => $value), without references or destructuring');
        }
        $valueName = $value->name;
        $keyName = $key?->name;
        return $this->eval($node->expr, $env, $frame, fn (Term $array, Env $env) => $this->need($array, Kind::List, $node->getStartLine(), $env, $frame, fn (Term $array) => $this->bind('items', $array, function (Term $array) use ($node, $env, $frame, $k, $valueName, $keyName): Tree {
            $line = $node->getStartLine();
            if ($array->type->kind === Kind::EmptyArray) {
                return $k($env);
            }
            $element = $array->type->value ?? throw new \LogicException('An array without a value type');
            $assigned = new Assignments([$node], $frame->class);
            if ($array->type->kind === Kind::List) {
                return $this->loop($assigned, $env, ['i' => '1'], $line, $frame, function (Env $env, array $internal, \Closure $again, \Closure $exit) use ($node, $frame, $array, $element, $valueName, $keyName): Tree {
                    [$i] = $internal;
                    $next = static fn (Env $env) => $again($env, ["{$i} + 1"]);
                    return $this->branch(Term::bool("{$i} > Len({$array->text})"), $env, $exit, function (Env $env) use ($node, $frame, $array, $element, $valueName, $keyName, $i, $next, $exit): Tree {
                        $inner = $env->withLocal($valueName, $this->known(new Term("{$array->text}[{$i}]", $element), $env));
                        if ($keyName !== null) {
                            $inner = $inner->withLocal($keyName, Term::int("{$i} - 1"));
                        }
                        $inner = $inner->withFacts([self::isIndex("{$i} - 1", $array)->text => true, "{$array->text} = <<>>" => false]);
                        return $this->statements($node->stmts, $inner, $frame->inLoop($exit, $next), $next);
                    });
                }, $k);
            }
            // What the variables hold after the loop would be the last key, which the model does not know.
            $env = $env->withLocals(array_diff_key($env->locals, array_flip(array_filter([$valueName, $keyName], is_string(...)))));
            $reason = MapLoop::check($node, $assigned, array_map(strval(...), array_keys($env->locals)), static fn (bool $isProperty, string $name) => ($isProperty
                ? $env->properties[$name] ?? null
                : $env->locals[$name] ?? null)?->type->kind === Kind::Map);
            if ($reason !== null) {
                throw $this->error(ucfirst($reason), $line, $frame);
            }
            $thrown = [];
            $throwing = $frame->withOnThrow(static function (string $class, Env $env, int $line, string $file) use ($frame, &$thrown): Tree {
                $thrown[$class] = true;
                return ($frame->onThrow)($class, $env, $line, $file);
            });
            $tree = $this->loop($assigned, $env, ['keys' => "DOMAIN {$array->text}"], $line, $frame, function (Env $env, array $internal, \Closure $again, \Closure $exit) use ($node, $throwing, $array, $element, $valueName, $keyName): Tree {
                [$keys] = $internal;
                $key = $this->names->addLocal($keyName ?? 'key');
                $bound = $this->names->addLocal('k');
                $next = static fn (Env $env) => $again($env, ["{$keys} \\ {{$key}}"]);
                return $this->branch(Term::bool("{$keys} = {}"), $env, $exit, function (Env $env) use ($node, $throwing, $array, $element, $valueName, $keyName, $keys, $key, $bound, $next, $exit): Tree {
                    $inner = $env->withLocal($valueName, $this->known(new Term("{$array->text}[{$key}]", $element), $env));
                    if ($keyName !== null) {
                        $inner = $inner->withLocal($keyName, new Term($key, $array->type->key ?? throw new \LogicException('A map without a key type')));
                    }
                    $inner = $inner->withFacts([$this->hasKey($key, $array)->text => true, "{$array->text} = <<>>" => false]);
                    return new LetTree($key, [], Tree::leaf("CHOOSE {$bound} \\in {$keys} : TRUE"), $this->statements($node->stmts, $inner, $throwing->inLoop($exit, $next), $next));
                });
            }, $k);
            $returns = (new NodeFinder())->findInstanceOf($node->stmts, Stmt\Return_::class) !== [];
            $breaks = (new NodeFinder())->findInstanceOf($node->stmts, Stmt\Break_::class) !== [];
            if (count($thrown) > 1 || ($thrown !== [] && ($returns || $breaks || $assigned->properties !== []))) {
                throw $this->error('This loop over a map may throw ' . implode(' or ', array_keys($thrown)) . ' for one key, after others had an effect or left it in another way; the order of the keys would matter, and the model does not keep it', $line, $frame);
            }
            return $tree;
        })));
    }

    /** @param \Closure(Env): Tree $k */
    private function for(Stmt\For_ $node, Env $env, Frame $frame, \Closure $k): Tree
    {
        $effects = function (array $exprs, Env $env, \Closure $k) use (&$effects, $frame): Tree {
            $expr = array_shift($exprs);
            return $expr === null ? $k($env) : $this->effect($expr, $env, $frame, static fn (Env $env) => $effects($exprs, $env, $k));
        };
        if (count($node->cond) > 1) {
            throw $this->unsupported($node, $frame, 'Use one condition');
        }
        $condition = $node->cond[0] ?? null;
        return $effects($node->init, $env, fn (Env $env) => $this->repeat(
            new Assignments([...$node->cond, ...$node->loop, ...$node->stmts], $frame->class),
            $condition,
            $node->stmts,
            static fn (Env $env, \Closure $k) => $effects($node->loop, $env, $k),
            $node->getStartLine(),
            $env,
            $frame,
            $k,
        ));
    }

    /** @param \Closure(Env): Tree $k */
    private function while(Stmt\While_ $node, Env $env, Frame $frame, \Closure $k): Tree
    {
        return $this->repeat(new Assignments([$node], $frame->class), $node->cond, $node->stmts, static fn (Env $env, \Closure $k) => $k($env), $node->getStartLine(), $env, $frame, $k);
    }

    /**
     * @param array<Stmt> $statements
     * @param \Closure(Env, \Closure(Env): Tree): Tree $step what `for` does between iterations
     * @param \Closure(Env): Tree $k
     */
    private function repeat(Assignments $assigned, ?Expr $condition, array $statements, \Closure $step, int $line, Env $env, Frame $frame, \Closure $k): Tree
    {
        return $this->loop($assigned, $env, ['turn' => '1'], $line, $frame, function (Env $env, array $internal, \Closure $again, \Closure $exit) use ($condition, $statements, $step, $line, $frame): Tree {
            [$turn] = $internal;
            $next = static fn (Env $env) => $step($env, static fn (Env $env) => $again($env, ["{$turn} + 1"]));
            $body = fn (Env $env) => $this->branch(
                Term::bool("{$turn} > " . self::MAX_ITERATIONS),
                $env,
                fn () => $this->stop('this loop did not end after ' . self::MAX_ITERATIONS . ' iterations', $line, $frame),
                fn (Env $env) => $this->statements($statements, $env, $frame->inLoop($exit, $next), $next),
            );
            return $condition === null ? $body($env) : $this->condition($condition, $env, $frame, $body, $exit);
        }, $k);
    }

    // Conditions

    /**
     * Branches on a condition. Each of the two ways is called at most once.
     *
     * @param \Closure(Env): Tree $then
     * @param \Closure(Env): Tree $else
     */
    private function condition(Expr $expr, Env $env, Frame $frame, \Closure $then, \Closure $else): Tree
    {
        if ($expr instanceof Expr\BooleanNot) {
            return $this->condition($expr->expr, $env, $frame, $else, $then);
        }
        $isAnd = self::isAnd($expr);
        if ($isAnd === null) {
            return $this->eval($expr, $env, $frame, fn (Term $term, Env $env) => $this->need($term, Kind::Bool, $expr->getStartLine(), $env, $frame, fn (Term $term) => $this->branch($term, $env, $then, $else)));
        }
        /** @var Expr\BinaryOp $expr */
        $term = $this->combine($expr, $isAnd, $env, $frame);
        if ($term !== null) {
            return $this->branch($term, $env, $then, $else);
        }
        // `a && b` as two decisions: b is only evaluated, and may only throw, when a is true.
        $holes = [];
        $meet = static function (Env $env) use (&$holes): Tree {
            return $holes[] = new Hole($env);
        };
        $second = fn (Env $env) => $isAnd
            ? $this->condition($expr->right, $env, $frame, $then, $meet)
            : $this->condition($expr->right, $env, $frame, $meet, $else);
        $tree = $isAnd
            ? $this->condition($expr->left, $env, $frame, $second, $meet)
            : $this->condition($expr->left, $env, $frame, $meet, $second);
        return $this->join($tree, $holes, $env, static fn (Env $env) => $isAnd ? $else($env) : $then($env));
    }

    private static function isAnd(Expr $expr): ?bool
    {
        return match (true) {
            $expr instanceof Expr\BinaryOp\BooleanAnd, $expr instanceof Expr\BinaryOp\LogicalAnd => true,
            $expr instanceof Expr\BinaryOp\BooleanOr, $expr instanceof Expr\BinaryOp\LogicalOr => false,
            default => null,
        };
    }

    /** `a && b` or `a || b` as one expression, when neither side can throw, stop or change anything. */
    private function combine(Expr\BinaryOp $expr, bool $isAnd, Env $env, Frame $frame): ?Term
    {
        $left = $this->straight($expr->left, $env, $frame);
        if ($left === null || !$this->isBool($left, $expr->left, $frame)) {
            return null;
        }
        $right = $this->straight($expr->right, $env->withFacts($isAnd ? $left->whenTrue : $left->whenFalse), $frame);
        if ($right === null || !$this->isBool($right, $expr->right, $frame)) {
            return null;
        }
        return $isAnd ? self::and($left, $right) : self::not(self::and(self::not($left), self::not($right)), self::or($left->text, $right->text));
    }

    /** Nullable booleans take the long way, which stops at null. */
    private function isBool(Term $term, Expr $expr, Frame $frame): bool
    {
        if ($term->type->kind !== Kind::Bool) {
            throw $this->error('`' . self::show($expr) . "` is {$term->type}, not bool: write the comparison", $expr->getStartLine(), $frame);
        }
        return !$term->type->nullable;
    }

    private static function and(Term $left, Term $right): Term
    {
        return Term::bool(Tla::and($left->text, $right->text), [...$left->whenTrue, ...$right->whenTrue]);
    }

    private static function or(string $left, string $right): string
    {
        return match (true) {
            $left === 'FALSE' => $right,
            $right === 'FALSE' => $left,
            $left === 'TRUE' => 'TRUE',
            default => Tla::wrap($left) . ' \/ ' . Tla::wrap($right),
        };
    }

    private static function not(Term $term, ?string $text = null): Term
    {
        if ($text === null) {
            $text = preg_match('/^(\w+|\w+\[\w+\]) (=|#) (null|<<>>|"[^"\\\\]*")$/', $term->text, $match) === 1
                ? "{$match[1]} " . ($match[2] === '=' ? '#' : '=') . " {$match[3]}"
                : Tla::not($term->text);
        }
        return Term::bool($text, $term->whenFalse, $term->whenTrue);
    }

    // Expressions

    /**
     * Evaluates an expression and goes on with its value.
     *
     * @param \Closure(Term, Env): Tree $k
     */
    private function eval(Expr $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        return match (true) {
            $expr instanceof Scalar\Int_ => $k($this->int($expr->value, $line, $frame), $env),
            $expr instanceof Scalar\String_ => $k(new Term($this->addString($expr->value, $frame->class->file, $line), Type::of(Kind::String)), $env),
            $expr instanceof Expr\ConstFetch => $k($this->constantName($expr, $frame), $env),
            $expr instanceof Expr\ClassConstFetch => $k($this->classConstant($expr, $frame), $env),
            $expr instanceof Expr\Variable => $k($this->variable($expr, $env, $frame), $env),
            $expr instanceof Expr\PropertyFetch => $this->eval($expr->var, $env, $frame, fn (Term $object, Env $env) => $k($this->property($expr, $object, $env, $frame), $env)),
            $expr instanceof Expr\ArrayDimFetch => $this->element($expr, $env, $frame, $k),
            $expr instanceof Expr\Array_ => $this->arrayLiteral($expr, $env, $frame, $k),
            $expr instanceof Expr\BooleanNot => $this->eval($expr->expr, $env, $frame, fn (Term $term, Env $env) => $this->need($term, Kind::Bool, $line, $env, $frame, static fn (Term $term) => $k(self::not($term), $env))),
            $expr instanceof Expr\UnaryMinus => $expr->expr instanceof Scalar\Int_
                ? $k($this->int(-$expr->expr->value, $line, $frame), $env)
                : $this->eval($expr->expr, $env, $frame, fn (Term $term, Env $env) => $this->need($term, Kind::Int, $line, $env, $frame, static fn (Term $term) => $k(Term::int('-' . Tla::wrap($term->text)), $env))),
            $expr instanceof Expr\UnaryPlus => $this->eval($expr->expr, $env, $frame, fn (Term $term, Env $env) => $this->need($term, Kind::Int, $line, $env, $frame, static fn (Term $term) => $k($term, $env))),
            $expr instanceof Expr\BinaryOp\Coalesce => $this->coalesce($expr, $env, $frame, $k),
            self::isAnd($expr) !== null => $this->andOr($expr, $env, $frame, $k),
            $expr instanceof Expr\BinaryOp => $this->eval($expr->left, $env, $frame, fn (Term $left, Env $env) => $this->eval(
                $expr->right,
                $env,
                $frame,
                fn (Term $right, Env $env) => $this->operate($expr->getOperatorSigil(), $left, $right, $expr, $env, $frame, static fn (Term $term) => $k($term, $env)),
            )),
            $expr instanceof Expr\Ternary && $expr->if !== null => $this->choose(fn (\Closure $give) => $this->condition(
                $expr->cond,
                $env,
                $frame,
                fn (Env $env) => $this->eval($expr->if, $env, $frame, $give),
                fn (Env $env) => $this->eval($expr->else, $env, $frame, $give),
            ), $env, $line, $frame, $k),
            $expr instanceof Expr\Match_ => $this->match($expr, $env, $frame, $k),
            $expr instanceof Expr\Throw_ => $this->throw($expr, $env, $frame),
            $expr instanceof Expr\Isset_ => $k($this->isset($expr, $env, $frame), $env),
            $expr instanceof Expr\MethodCall => $this->eval($expr->var, $env, $frame, fn (Term $object, Env $env) => $this->methodCall($expr, $object, $env, $frame, $k)),
            $expr instanceof Expr\StaticCall => $this->staticCall($expr, $env, $frame, $k),
            $expr instanceof Expr\FuncCall => $this->functionCall($expr, $env, $frame, $k),
            $expr instanceof Expr\Assign, $expr instanceof Expr\AssignOp, $expr instanceof Expr\PreInc, $expr instanceof Expr\PreDec,
            $expr instanceof Expr\PostInc, $expr instanceof Expr\PostDec => throw $this->unsupported($expr, $frame, 'Assign in a statement of its own, not inside an expression'),
            $expr instanceof Scalar\Float_ => throw $this->unsupported($expr, $frame, 'TLA+ has no floating-point numbers'),
            $expr instanceof Expr\BinaryOp\Concat, $expr instanceof Scalar\InterpolatedString => throw $this->unsupported($expr, $frame, 'Strings can be compared and stored, not built'),
            $expr instanceof Expr\Empty_ => throw $this->unsupported($expr, $frame, 'Compare with [] or null'),
            $expr instanceof Expr\New_, $expr instanceof Expr\Clone_, $expr instanceof Expr\Instanceof_ => throw $this->unsupported($expr, $frame, 'The model has one object, the one being checked'),
            $expr instanceof Expr\Ternary => throw $this->unsupported($expr, $frame, 'The short form asks whether a value is like true, which depends on its type; write the comparison and both results'),
            $expr instanceof Expr\Closure, $expr instanceof Expr\ArrowFunction => throw $this->unsupported($expr, $frame, 'A function is not a value in the model; only arrow functions written in the call to array_map(), array_filter() and the like are translated'),
            $expr instanceof Expr\Cast => throw $this->unsupported($expr, $frame, 'Values are not converted; to divide integers, use intdiv()'),
            default => throw $this->unsupported($expr, $frame),
        };
    }

    private function andOr(Expr\BinaryOp $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $term = $this->combine($expr, (bool) self::isAnd($expr), $env, $frame);
        if ($term !== null) {
            return $k($term, $env);
        }
        return $this->choose(fn (\Closure $give) => $this->condition(
            $expr,
            $env,
            $frame,
            static fn (Env $env) => $give(Term::bool('TRUE'), $env),
            static fn (Env $env) => $give(Term::bool('FALSE'), $env),
        ), $env, $expr->getStartLine(), $frame, $k);
    }

    /**
     * @param list<Expr> $exprs
     * @param \Closure(list<Term>, Env): Tree $k
     */
    private function evalAll(array $exprs, Env $env, Frame $frame, \Closure $k): Tree
    {
        $go = function (int $index, array $terms, Env $env) use (&$go, $exprs, $frame, $k): Tree {
            return isset($exprs[$index])
                ? $this->eval($exprs[$index], $env, $frame, static fn (Term $term, Env $env) => $go($index + 1, [...$terms, $term], $env))
                : $k($terms, $env);
        };
        return $go(0, [], $env);
    }

    private function int(int $value, int $line, Frame $frame): Term
    {
        if ($value < IntValue::MIN || $value > IntValue::MAX) {
            throw $this->error("The integer {$value} does not fit in 32 bits, which is all TLC has", $line, $frame);
        }
        return Term::int((string) $value);
    }

    private function constantName(Expr\ConstFetch $expr, Frame $frame): Term
    {
        return match ($expr->name->toLowerString()) {
            'true' => Term::bool('TRUE'),
            'false' => Term::bool('FALSE'),
            'null' => new Term('null', Type::of(Kind::Null)),
            'php_int_max', 'php_int_min' => throw $this->unsupported($expr, $frame, 'It does not fit in 32 bits, which is all TLC has'),
            default => throw $this->unsupported($expr, $frame),
        };
    }

    private function findClass(Node $name, Frame $frame): ?ClassInfo
    {
        if (!$name instanceof Node\Name) {
            return null;
        }
        return in_array($name->toLowerString(), ['self', 'static'], true) ? $frame->class : $this->sources->find($name->toString(), $frame->class->file);
    }

    private function classConstant(Expr\ClassConstFetch $expr, Frame $frame): Term
    {
        $class = $this->findClass($expr->class, $frame);
        $name = $expr->name instanceof Node\Identifier ? $expr->name->toString() : '';
        if ($class === null || strtolower($name) === 'class') {
            throw $this->unsupported($expr, $frame, $class === null ? 'The class was not found' : '');
        }
        if (array_key_exists($name, $class->cases)) {
            return new Term(Tla::string($name), Type::enum($class));
        }
        $value = $class->constants[$name] ?? throw $this->unsupported($expr, $frame, "{$class->shortName} does not declare it");
        return $this->within("{$class->name}::{$name}", $expr->getStartLine(), $frame, fn () => $this->constant($value, $class));
    }

    private function within(string $name, int $line, Frame $frame, \Closure $do): mixed
    {
        if (in_array($name, $this->stack, true)) {
            throw $this->error("{$name} is recursive, which is not supported", $line, $frame);
        }
        $stack = $this->stack;
        $this->stack[] = $name;
        try {
            return $do();
        } finally {
            $this->stack = $stack;
        }
    }

    private function variable(Expr\Variable $expr, Env $env, Frame $frame): Term
    {
        if (!is_string($expr->name)) {
            throw $this->unsupported($expr, $frame);
        }
        if ($expr->name === 'this') {
            return $frame->object ?? throw $this->error('There is no $this here', $expr->getStartLine(), $frame);
        }
        $term = $env->locals[$expr->name]
            ?? throw $this->error("\${$expr->name} may be undefined here, or hold different types", $expr->getStartLine(), $frame);
        return $this->known($term, $env);
    }

    private function property(Expr\PropertyFetch $expr, Term $object, Env $env, Frame $frame): Term
    {
        $name = $expr->name instanceof Node\Identifier ? $expr->name->toString() : throw $this->unsupported($expr, $frame);
        if ($object->type->kind === Kind::Enum && !$object->type->nullable && $object->type->enum !== null) {
            return $this->enumProperty($expr, $name, $object, $object->type->enum, $frame);
        }
        if ($object->type->kind !== Kind::This) {
            throw $this->unsupported($expr, $frame, "`" . self::show($expr->var) . "` is {$object->type}");
        }
        $term = ($object->text === self::BEFORE ? $this->before : $env->properties)[$name] ?? throw $this->error(isset($frame->class->properties[$name])
            ? "The property \${$name} may not be initialized here"
            : "{$frame->class->shortName} does not declare the property \${$name}", $expr->getStartLine(), $frame);
        return $this->known($term, $env);
    }

    private function enumProperty(Expr $expr, string $name, Term $object, ClassInfo $enum, Frame $frame): Term
    {
        if ($name === 'name') {
            foreach (array_keys($enum->cases) as $case) {
                $this->addString($case, $enum->file, $enum->line);
            }
            return new Term($object->text, Type::of(Kind::String));
        }
        $first = $enum->cases === [] ? null : reset($enum->cases);
        if ($name !== 'value' || $first === null) {
            throw $this->unsupported($expr, $frame);
        }
        $this->enumValues[$enum->name] ??= [$this->names->addGlobal("{$enum->shortName}_value"), $enum];
        return new Term("{$this->enumValues[$enum->name][0]}({$object->text})", Type::of($this->constant($first, $enum)->type->kind));
    }

    /** The definition of an enum's `->value`. */
    public function defineEnumValue(ClassInfo $enum, string $name): string
    {
        $arms = [];
        foreach ($enum->cases as $case => $value) {
            $arms[] = 'case_ = ' . Tla::string($case) . ' -> ' . ($value === null ? 'null' : $this->constant($value, $enum)->text);
        }
        return "{$name}(case_) ==\n    CASE " . implode("\n      [] ", $arms);
    }

    /** The term with null left out when it is known not to be null here. */
    private function known(Term $term, Env $env): Term
    {
        return $term->type->nullable && $term->type->kind !== Kind::Null && ($env->facts[self::nullTest($term->text)] ?? null) === false
            ? $term->withType($term->type->withNullable(false))
            : $term;
    }

    private static function nullTest(string $text): string
    {
        return Tla::wrap($text) . ' = null';
    }

    private static function isNull(Term $term): Term
    {
        return Term::bool(self::nullTest($term->text));
    }

    /**
     * Goes on with a value of a kind an operation needs. PHP converts other
     * kinds; the translation refuses them, and stops the checker at null.
     *
     * @param \Closure(Term): Tree $k
     */
    private function need(Term $term, Kind $kind, int $line, Env $env, Frame $frame, \Closure $k): Tree
    {
        $isRight = $kind === Kind::List ? $term->type->isArray() : $term->type->kind === $kind;
        if (!$isRight) {
            $wanted = $kind === Kind::List ? 'an array with a PHPDoc type list<T> or array<K, V>' : strtolower($kind->name);
            throw $this->error("{$term->type} is used where the translation needs {$wanted}" . ($kind === Kind::Bool ? ': write the comparison' : ''), $line, $frame);
        }
        if (!$term->type->nullable) {
            return $k($term);
        }
        $rest = $term->withType($term->type->withNullable(false));
        return $this->branch(self::isNull($term), $env, fn () => $this->stop('null is used as ' . $rest->type, $line, $frame), static fn () => $k($rest));
    }

    /**
     * Passes a value to a declared type: a parameter, a result, a property. As
     * PHP does, null throws a TypeError when the type does not allow it.
     *
     * @param \Closure(Term): Tree $k
     */
    private function convert(Term $term, Type $type, string $subject, int $line, Env $env, Frame $frame, \Closure $k): Tree
    {
        if (!$type->accepts($term->type)) {
            $hint = $type->kind === Kind::Map && $term->type->kind === Kind::List ? '. If its keys are always 0, 1, 2 and so on, declare it as list<T> in its PHPDoc' : '';
            throw $this->error("{$subject} is {$type}, but gets {$term->type}{$hint}", $line, $frame);
        }
        $converted = $term->withType($type->kind === Kind::Null ? $type : $type->withNullable($term->type->nullable));
        if (!$term->type->nullable || $type->nullable) {
            return $k($converted);
        }
        $throw = fn (Env $env) => $this->throwing('TypeError', $env, $line, $frame);
        return $term->type->kind === Kind::Null
            ? $throw($env)
            : $this->branch(self::isNull($term), $env, $throw, static fn () => $k($converted->withType($type)));
    }

    /**
     * A binary operator other than `&&`, `||` and `??`, on values in order.
     *
     * @param \Closure(Term): Tree $k
     */
    private function operate(string $operator, Term $left, Term $right, Expr $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        if (in_array($operator, ['===', '!==', '==', '!='], true)) {
            $term = $this->equals($left, $right, strlen($operator) === 3, $expr, $frame);
            return $k($operator[0] === '!' ? self::not($term) : $term);
        }
        if ($operator === 'xor') {
            return $this->need($left, Kind::Bool, $line, $env, $frame, fn (Term $left) => $this->need($right, Kind::Bool, $line, $env, $frame, static fn (Term $right) => $k(Term::bool(Tla::wrap($left->text) . ' # ' . Tla::wrap($right->text)))));
        }
        if (!in_array($operator, ['+', '-', '*', '%', '**', '<', '<=', '>', '>=', '<=>'], true)) {
            throw $this->unsupported($expr, $frame, $operator === '/' ? 'Division may give a float; use intdiv()' : ($operator === '.' ? 'Strings can be compared and stored, not built' : ''));
        }
        return $this->need($left, Kind::Int, $line, $env, $frame, fn (Term $left) => $this->need($right, Kind::Int, $line, $env, $frame, function (Term $right) use ($operator, $left, $expr, $line, $env, $frame, $k): Tree {
            [$a, $b] = [Tla::wrap($left->text), Tla::wrap($right->text)];
            if ($operator === '%') {
                return $this->divide('PhpMod', $left, $right, $line, $env, $frame, $k);
            }
            if ($operator === '**') {
                if (preg_match('/^\d+$/', $right->text) !== 1) {
                    throw $this->unsupported($expr, $frame, 'The exponent must be a literal, zero or more: others may give a float');
                }
                return $k(Term::int($right->text === '0' ? '1' : "{$a} ^ {$b}"));
            }
            return $k(match ($operator) {
                '+', '-', '*' => Term::int("{$a} {$operator} {$b}"),
                '<=>' => Term::int("IF {$a} < {$b} THEN -1 ELSE IF {$a} > {$b} THEN 1 ELSE 0"),
                default => Term::bool(Tla::operand($left->text) . " {$operator} " . Tla::operand($right->text)),
            });
        }));
    }

    /** `%` and intdiv(): they throw when the divisor is zero. */
    private function divide(string $helper, Term $left, Term $right, int $line, Env $env, Frame $frame, \Closure $k): Tree
    {
        return $this->branch(
            self::isZero($right),
            $env,
            fn (Env $env) => $this->throwing('DivisionByZeroError', $env, $line, $frame),
            fn () => $k(Term::int($this->helper($helper) . "({$left->text}, {$right->text})")),
        );
    }

    private static function isZero(Term $term): Term
    {
        return preg_match('/^-?\d+$/', $term->text) === 1
            ? Term::bool((int) $term->text === 0 ? 'TRUE' : 'FALSE')
            : Term::bool(Tla::operand($term->text) . ' = 0');
    }

    /** `===` (strict) or `==` between two values, or an error when TLA+'s equality could differ from PHP's. */
    private function equals(Term $left, Term $right, bool $isStrict, Expr $expr, Frame $frame): Term
    {
        [$a, $b] = [$left->type, $right->type];
        if ($a->kind === Kind::Null || $b->kind === Kind::Null) {
            $other = $a->kind === Kind::Null ? $right : $left;
            if (!$isStrict) {
                throw $this->unsupported($expr, $frame, '== finds null equal to 0, false, "" and []; use ===');
            }
            return match (true) {
                $other->type->kind === Kind::Null => Term::bool('TRUE'),
                !$other->type->nullable => Term::bool('FALSE'),
                default => self::isNull($other),
            };
        }
        if ($a->kind === Kind::UnknownArray || $b->kind === Kind::UnknownArray || $a->kind === Kind::This || $a->join($b) === null) {
            throw $this->unsupported($expr, $frame, "It compares {$a} with {$b}");
        }
        if ($isStrict && ($a->hasKeyOrder() || $b->hasKeyOrder()) && $a->kind !== Kind::EmptyArray && $b->kind !== Kind::EmptyArray) {
            throw $this->unsupported($expr, $frame, '=== on maps compares the order of their keys, which the model does not keep; use ==');
        }
        if (!$isStrict && ($a->containsNull() || $b->containsNull())) {
            throw $this->unsupported($expr, $frame, '== finds null equal to 0, false, "" and []; use ===');
        }
        if (!$isStrict && $a->containsString() && $b->containsString()) {
            $this->refuseNumericStrings('== compares numeric strings as numbers', $expr->getStartLine(), $frame);
        }
        foreach ([[$left, $right], [$right, $left]] as [$one, $two]) {
            if ($two->text === 'TRUE' && !$one->type->nullable) {
                return $one;
            }
            if ($two->text === 'FALSE' && !$one->type->nullable) {
                return self::not($one);
            }
            if ($two->text === '0' && preg_match('/^Len\((\w+)\)$/', $one->text, $match) === 1) {
                return Term::bool("{$match[1]} = <<>>");
            }
        }
        $facts = [];
        foreach ([[$left, $b], [$right, $a]] as [$one, $otherType]) {
            if ($one->type->nullable && !$otherType->nullable) {
                $facts[self::nullTest($one->text)] = false;
            }
        }
        return Term::bool(Tla::operand($left->text) . ' = ' . Tla::operand($right->text), $facts);
    }

    private function refuseNumericStrings(string $reason, int $line, Frame $frame): void
    {
        $this->numericStrings ??= [$reason, $frame->class->file, $line];
    }

    /** @param \Closure(Term, Env): Tree $k */
    private function match(Expr\Match_ $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        $isOnTrue = $expr->cond instanceof Expr\ConstFetch && $expr->cond->name->toLowerString() === 'true';
        $default = null;
        $arms = [];
        foreach ($expr->arms as $arm) {
            if ($arm->conds === null) {
                $default = $arm->body;
            }
            foreach ($arm->conds ?? [] as $index => $condition) {
                $arms[] = [$condition, $arm->body, $index];
            }
        }
        $build = function (Term $subject, Env $env, \Closure $give) use ($expr, $frame, $line, $isOnTrue, $default, $arms): Tree {
            $case = $subject->type->enum;
            $left = $subject->type->kind === Kind::Enum && !$subject->type->nullable && $case !== null ? array_fill_keys(array_map(Tla::string(...), array_keys($case->cases)), true) : null;
            $go = function (int $index, Env $env, ?array $left) use (&$go, $expr, $frame, $line, $isOnTrue, $default, $arms, $subject, $give): Tree {
                if (!isset($arms[$index])) {
                    return $default !== null
                        ? $this->eval($default, $env, $frame, $give)
                        : $this->throwing('UnhandledMatchError', $env, $line, $frame);
                }
                // Conditions of one arm that can be tested together are.
                [$condition, $body] = $arms[$index];
                if ($isOnTrue) {
                    return $this->condition(
                        $condition,
                        $env,
                        $frame,
                        fn (Env $env) => $this->eval($body, $env, $frame, $give),
                        static fn (Env $env) => $go($index + 1, $env, null),
                    );
                }
                $test = null;
                do {
                    [$condition] = $arms[$index];
                    $value = $this->straight($condition, $env, $frame)
                        ?? throw $this->unsupported($condition, $frame, 'A condition of match must not throw or change anything');
                    $equal = $this->equals($subject, $value, true, $expr, $frame);
                    $test = $test === null ? $equal : self::not(self::and(self::not($test), self::not($equal)), self::or($test->text, $equal->text));
                    unset($left[$value->text]);
                    $index++;
                } while (isset($arms[$index]) && $arms[$index][2] > 0);
                if ($left === []) {
                    return $this->eval($body, $env, $frame, $give);
                }
                return $this->branch(
                    $test,
                    $env,
                    fn (Env $env) => $this->eval($body, $env, $frame, $give),
                    static fn (Env $env) => $go($index, $env, $left),
                );
            };
            return $go(0, $env, $left);
        };
        if ($isOnTrue) {
            return $this->choose(static fn (\Closure $give) => $build(Term::bool('TRUE'), $env, $give), $env, $line, $frame, $k);
        }
        return $this->eval($expr->cond, $env, $frame, fn (Term $subject, Env $env) => $this->choose(
            fn (\Closure $give) => $this->bind('subject', $subject, static fn (Term $subject) => $build($subject, $env, $give)),
            $env,
            $line,
            $frame,
            $k,
        ));
    }

    private function throw(Expr\Throw_ $expr, Env $env, Frame $frame): Tree
    {
        $exception = $expr->expr;
        $class = match (true) {
            $exception instanceof Expr\New_ && $exception->class instanceof Node\Name => $exception->class->toString(),
            $exception instanceof Expr\StaticCall && $exception->class instanceof Node\Name && $exception->name instanceof Node\Identifier
                && !in_array($exception->class->toLowerString(), ['self', 'static'], true) => "{$exception->class}::{$exception->name}()",
            default => throw $this->unsupported($expr, $frame, 'Throw a new exception'),
        };
        // Its arguments become a message, which the model leaves out; they must do nothing else.
        foreach ($exception->args as $argument) {
            $effect = (new NodeFinder())->findFirst([$argument], static fn (Node $node) => $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall
                || $node instanceof Expr\StaticCall || $node instanceof Expr\Throw_ || $node instanceof Expr\Include_ || $node instanceof Expr\Exit_ || $node instanceof Expr\Eval_
                || Assignments::getTargets($node) !== []
                || ($node instanceof Expr\FuncCall && !($node->name instanceof Node\Name && in_array($node->name->toLowerString(), ['sprintf', 'implode', 'count', 'json_encode', 'var_export', 'strval', 'number_format', 'get_debug_type'], true))));
            if ($effect !== null) {
                throw $this->unsupported($effect, $frame, 'The arguments of an exception must not call or change anything');
            }
        }
        return $this->throwing($class, $env, $expr->getStartLine(), $frame);
    }

    // Null and undefined keys

    private function isset(Expr\Isset_ $expr, Env $env, Frame $frame): Term
    {
        $all = null;
        foreach ($expr->vars as $variable) {
            [$condition] = $this->find($variable, $env, $frame);
            $all = $all === null ? $condition : self::and($all, $condition);
            $env = $env->withFacts($condition->whenTrue);
        }
        return $all ?? Term::bool('TRUE');
    }

    /**
     * What `isset` and `??` ask of a variable, property or element: whether it
     * is there and not null, and its value then.
     *
     * @return array{Term, Term}
     */
    private function find(Expr $expr, Env $env, Frame $frame): array
    {
        if (!$expr instanceof Expr\ArrayDimFetch) {
            $term = $this->straight($expr, $env, $frame) ?? throw $this->unsupported($expr, $frame);
            return [
                $term->type->kind === Kind::Null ? Term::bool('FALSE') : ($term->type->nullable ? self::not(self::isNull($term)) : Term::bool('TRUE')),
                $term->withType($term->type->withNullable($term->type->kind === Kind::Null)),
            ];
        }
        [$there, $array] = $this->find($expr->var, $env, $frame);
        $env = $env->withFacts($there->whenTrue);
        if ($expr->dim === null) {
            throw $this->unsupported($expr, $frame);
        }
        $key = $this->straight($expr->dim, $env, $frame) ?? throw $this->unsupported($expr->dim, $frame, 'A key must not throw or change anything here');
        if ($array->type->kind === Kind::EmptyArray || $array->type->kind === Kind::Null) {
            return [Term::bool('FALSE'), new Term('null', Type::of(Kind::Null))];
        }
        [$exists, $element] = $this->locate($array, $key, $expr, $frame);
        $element = $this->known($element, $env);
        $condition = self::and($there, ($env->facts[$exists->text] ?? null) === true ? Term::bool('TRUE') : $exists);
        if ($element->type->nullable) {
            $condition = self::and($condition, self::not(self::isNull($element)));
        }
        return [$condition, $element->withType($element->type->withNullable(false))];
    }

    /**
     * An element of an array: whether the key is defined, and the value.
     *
     * @return array{Term, Term}
     */
    private function locate(Term $array, Term $key, Expr $expr, Frame $frame): array
    {
        if (!$array->type->isArray() || $array->type->value === null) {
            throw $this->unsupported($expr, $frame, "It reads an element of {$array->type}, which needs a PHPDoc type list<T> or array<K, V>");
        }
        $this->checkKey($array->type, $key, $expr, $frame);
        $name = Tla::wrap($array->text);
        return $array->type->kind === Kind::List
            ? [self::isIndex($key->text, $array), new Term("{$name}[" . Tla::shift($key->text, 1) . ']', $array->type->value)]
            : [$this->hasKey($key->text, $array), new Term("{$name}[{$key->text}]", $array->type->value)];
    }

    private function hasKey(string $key, Term $map): Term
    {
        $text = $map->type->key?->kind === Kind::String
            ? $this->helper('PhpHas') . "({$map->text}, {$key})"
            : Tla::wrap($key) . ' \\in DOMAIN ' . Tla::wrap($map->text);
        return Term::bool($text, [Tla::wrap($map->text) . ' = <<>>' => false]);
    }

    private static function isIndex(string $key, Term $list): Term
    {
        return Term::bool(Tla::wrap($key) . " \\in 0..(Len({$list->text}) - 1)", [Tla::wrap($list->text) . ' = <<>>' => false]);
    }

    /** PHP converts keys of other types; the translation only takes integers and strings, and no string that is a number. */
    private function checkKey(Type $array, Term $key, Expr $expr, Frame $frame): void
    {
        $expected = $array->kind === Kind::List ? Kind::Int : $array->key?->kind;
        if ($key->type->nullable || $key->type->kind !== $expected) {
            throw $this->unsupported($expr, $frame, "The key is {$key->type}, and the array is {$array}");
        }
        if ($expected === Kind::String) {
            $this->refuseNumericStrings('PHP turns an array key like "5" into the integer 5', $expr->getStartLine(), $frame);
        }
    }

    /** @param \Closure(Term, Env): Tree $k */
    private function element(Expr\ArrayDimFetch $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        if ($expr->dim === null) {
            throw $this->unsupported($expr, $frame);
        }
        return $this->eval($expr->var, $env, $frame, fn (Term $array, Env $env) => $this->need($array, Kind::List, $line, $env, $frame, fn (Term $array) => $this->eval($expr->dim, $env, $frame, function (Term $key, Env $env) use ($expr, $array, $line, $frame, $k): Tree {
            if ($array->type->kind === Kind::EmptyArray) {
                return $this->stop('this key is undefined, the array is empty', $line, $frame);
            }
            [$exists, $element] = $this->locate($array, $key, $expr, $frame);
            return $this->branch($exists, $env, fn (Env $env) => $k($this->known($element, $env), $env), fn () => $this->stop('undefined array key in ' . self::show($expr), $line, $frame));
        })));
    }

    /** @param \Closure(Term, Env): Tree $k */
    private function coalesce(Expr\BinaryOp\Coalesce $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        if ($expr->left instanceof Expr\Variable || $expr->left instanceof Expr\PropertyFetch || $expr->left instanceof Expr\ArrayDimFetch) {
            [$condition, $value] = $this->find($expr->left, $env, $frame);
            return $this->choose(fn (\Closure $give) => $this->branch(
                $condition,
                $env,
                static fn (Env $env) => $give($value, $env),
                fn (Env $env) => $this->eval($expr->right, $env, $frame, $give),
            ), $env, $line, $frame, $k);
        }
        return $this->eval($expr->left, $env, $frame, fn (Term $left, Env $env) => $this->choose(fn (\Closure $give) => $this->bind('value', $left, fn (Term $left) => match (true) {
            $left->type->kind === Kind::Null => $this->eval($expr->right, $env, $frame, $give),
            !$left->type->nullable => $give($left, $env),
            default => $this->branch(
                self::isNull($left),
                $env,
                fn (Env $env) => $this->eval($expr->right, $env, $frame, $give),
                static fn (Env $env) => $give($left->withType($left->type->withNullable(false)), $env),
            ),
        }), $env, $line, $frame, $k));
    }

    /** @param \Closure(Term, Env): Tree $k */
    private function arrayLiteral(Expr\Array_ $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        if ($expr->items === []) {
            return $k(new Term('<<>>', Type::of(Kind::EmptyArray)), $env);
        }
        $exprs = [];
        $keyed = 0;
        $spreads = 0;
        foreach ($expr->items as $item) {
            if ($item->byRef) {
                throw $this->unsupported($expr, $frame);
            }
            if ($item->key !== null) {
                $exprs[] = $item->key;
                $keyed++;
            }
            $exprs[] = $item->value;
            $spreads += $item->unpack ? 1 : 0;
        }
        if ($keyed !== 0 && $keyed !== count($expr->items)) {
            throw $this->unsupported($expr, $frame, 'Give every element a key, or none');
        }
        return $this->evalAll($exprs, $env, $frame, function (array $terms, Env $env) use ($expr, $frame, $keyed, $spreads, $k): Tree {
            $line = $expr->getStartLine();
            $value = null;
            $key = null;
            $texts = [];
            $add = function (Type $type) use (&$value, $line, $frame): void {
                $value = $value === null ? $type : $value->join($type) ?? throw $this->error("This array mixes {$value} and {$type}", $line, $frame);
            };
            if ($keyed > 0) {
                foreach (array_chunk($terms, 2) as [$name, $term]) {
                    $key ??= Type::of($name->type->kind);
                    if ($key->kind !== Kind::Int && $key->kind !== Kind::String) {
                        throw $this->unsupported($expr, $frame, 'Keys must be integers or strings');
                    }
                    $this->checkKey(Type::map($key, $term->type), $name, $expr, $frame);
                    $add($term->type);
                    $texts[] = Tla::wrap($name->text) . ' :> ' . Tla::wrap($term->text);
                }
                // The last of two equal keys wins in PHP, the first one in @@.
                return $k(new Term(implode(' @@ ', array_map(static fn (string $text) => "({$text})", array_reverse($texts))), Type::map($key, $value)), $env);
            }
            if ($spreads === 0) {
                foreach ($terms as $term) {
                    $add($term->type);
                    $texts[] = $term->text;
                }
                return $k(new Term(Tla::tuple($texts), Type::listOf($value)), $env);
            }
            foreach ($terms as $index => $term) {
                if (!$expr->items[$index]->unpack) {
                    $add($term->type);
                    $texts[] = Tla::tuple([$term->text]);
                } elseif ($term->type->kind === Kind::List && !$term->type->nullable && $term->type->value !== null) {
                    $add($term->type->value);
                    $texts[] = Tla::wrap($term->text);
                } elseif ($term->type->kind !== Kind::EmptyArray) {
                    throw $this->unsupported($expr, $frame, "Only lists can be unpacked, not {$term->type}");
                }
            }
            return $k($value === null
                ? new Term('<<>>', Type::of(Kind::EmptyArray))
                : new Term(implode(' \o ', $texts), Type::listOf($value)), $env);
        });
    }

    // Calls

    /** @param \Closure(Term, Env): Tree $k */
    private function methodCall(Expr\MethodCall $expr, Term $object, Env $env, Frame $frame, \Closure $k): Tree
    {
        $class = match (true) {
            $object->type->kind === Kind::This => $frame->class,
            $object->type->kind === Kind::Enum => $object->type->enum,
            default => null,
        };
        if ($class === null || !$expr->name instanceof Node\Identifier) {
            throw $this->unsupported($expr, $frame, 'Only methods of $this and of enums can be called');
        }
        $method = $class->getMethod($expr->name->toString()) ?? throw $this->unsupported($expr, $frame, "{$class->shortName} does not declare this method");
        if ($object->text === self::BEFORE) {
            throw $this->unsupported($expr, $frame, 'Of the object before the step, only properties can be read');
        }
        if ($object->type->kind === Kind::This) {
            return $this->invoke($method, $object, $expr, $env, $frame, $k);
        }
        return $this->need($object, Kind::Enum, $expr->getStartLine(), $env, $frame, fn (Term $object) => $this->invoke($method, $object, $expr, $env, $frame, $k));
    }

    /** @param \Closure(Term, Env): Tree $k */
    private function staticCall(Expr\StaticCall $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $class = $this->findClass($expr->class, $frame);
        if ($class === null || !$expr->name instanceof Node\Identifier) {
            throw $this->unsupported($expr, $frame, 'The class was not found');
        }
        $name = $expr->name->toString();
        if ($class->isEnum && strtolower($name) === 'cases') {
            $cases = array_map(Tla::string(...), array_keys($class->cases));
            return $k(new Term(Tla::tuple($cases), Type::listOf(Type::enum($class))), $env);
        }
        $method = $class->getMethod($name) ?? throw $this->unsupported($expr, $frame, "{$class->shortName} does not declare this method");
        $this_ = $method->node->isStatic() || $class !== $frame->class ? null : $frame->object;
        if ($this_ === null && !$method->node->isStatic()) {
            throw $this->unsupported($expr, $frame, 'The method is not static');
        }
        return $this->invoke($method, $this_, $expr, $env, $frame, $k);
    }

    /**
     * Translates the called method in place, with its parameters as new variables.
     *
     * @param \Closure(Term, Env): Tree $k
     */
    private function invoke(MethodInfo $method, ?Term $object, Expr\MethodCall|Expr\StaticCall $call, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $call->getStartLine();
        $parameters = $method->getParameters();
        $exprs = [];
        foreach ($call->args as $index => $argument) {
            if (!$argument instanceof Node\Arg || $argument->unpack) {
                throw $this->unsupported($call, $frame);
            }
            $position = $argument->name === null ? $index : array_search($argument->name->toString(), array_map(static fn (ParameterInfo $parameter) => $parameter->name, $parameters), true);
            if ($position === false || !isset($parameters[$position])) {
                throw $this->unsupported($call, $frame, "{$method->getLabel()} does not declare this argument");
            }
            if (isset($exprs[$position])) {
                throw $this->unsupported($call, $frame, "\${$parameters[$position]->name} gets two values");
            }
            $exprs[$position] = $argument->value;
        }
        $positions = array_keys($exprs);
        return $this->evalAll(array_values($exprs), $env, $frame, function (array $terms, Env $env) use ($method, $object, $positions, $parameters, $line, $frame, $k): Tree {
            $given = array_combine($positions, $terms);
            $locals = $env->locals;
            $go = function (int $index, array $arguments, Env $env, \Closure $give) use (&$go, $method, $object, $given, $parameters, $locals, $line, $frame): Tree {
                if (!isset($parameters[$index])) {
                    return $this->within($method->getLabel(), $line, $frame, fn () => $this->body(
                        $method,
                        $object,
                        $env->withLocals($arguments),
                        static fn (?Term $term, Env $env) => $give($term ?? new Term('null', Type::of(Kind::Null)), $env->withLocals($locals)),
                        $frame->onThrow,
                    ));
                }
                $parameter = $parameters[$index];
                $term = $given[$index] ?? ($parameter->default === null
                    ? throw $this->error("{$method->getLabel()} needs a value for \${$parameter->name}", $line, $frame)
                    : $this->constant($parameter->default, $method->class));
                return $this->convert($term, $parameter->type, "\${$parameter->name} of {$method->getLabel()}", $line, $env, $frame, fn (Term $term) => $this->bind(
                    $parameter->name,
                    $term,
                    static fn (Term $term) => $go($index + 1, [...$arguments, $parameter->name => $term], $env, $give),
                ));
            };
            return $this->choose(static fn (\Closure $give) => $go(0, [], $env, $give), $env, $line, $frame, $k);
        });
    }

    /**
     * @param \Closure(?Term, Env, int): Tree $onReturn
     * @param \Closure(string, Env, int, string): Tree $onThrow
     */
    private function body(MethodInfo $method, ?Term $object, Env $env, \Closure $onReturn, \Closure $onThrow): Tree
    {
        $statements = $method->node->stmts ?? throw new PhpSourceError("{$method->getLabel()} has no body", $method->class->file, $method->getLine());
        $returnType = $method->getReturnType();
        $frame = new Frame($method->class, $object, $returnType?->kind === Kind::Null ? null : $returnType, $onReturn, $onThrow);
        $end = $method->node->getEndLine();
        return $this->within($method->getLabel() . ' ', $method->getLine(), $frame, fn () => $this->statements($statements, $env, $frame, fn (Env $env) => $returnType === null || $returnType->kind === Kind::Null
            ? $onReturn(null, $env, $end)
            : $this->throwing('TypeError', $env, $end, $frame)));
    }

    /** @param \Closure(Term, Env): Tree $k */
    private function functionCall(Expr\FuncCall $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $name = $expr->name instanceof Node\Name ? strtolower($expr->name->getLast()) : '';
        $line = $expr->getStartLine();
        if ($name === '' || $this->sources->declaresFunction($expr->name instanceof Node\Name ? ($expr->name->getAttribute('namespacedName')?->toString() ?? $expr->name->toString()) : '', $frame->class->file)) {
            throw $this->unsupported($expr, $frame);
        }
        foreach ($expr->args as $argument) {
            if (!$argument instanceof Node\Arg || $argument->unpack || $argument->name !== null) {
                throw $this->unsupported($expr, $frame, 'Pass the arguments of built-in functions by position');
            }
        }
        if (in_array($name, ['array_pop', 'array_shift'], true)) {
            $root = isset($expr->args[0]) ? Assignments::getRoot($expr->args[0]->value) : null;
            if ($root === null || !$root[0]) {
                throw $this->unsupported($expr, $frame, 'Assign its result in a statement of its own');
            }
            return $this->pop($expr, $env, $frame, $k);
        }
        if (in_array($name, ['array_map', 'array_filter'], true)) {
            return $this->mapOrFilter($name, $expr, $env, $frame, $k);
        }
        if ($name === 'array_values' && ($expr->args[0]->value ?? null) instanceof Expr\FuncCall && $expr->args[0]->value->name instanceof Node\Name && $expr->args[0]->value->name->toLowerString() === 'array_filter') {
            return $this->mapOrFilter('array_values', $expr->args[0]->value, $env, $frame, $k);
        }
        return $this->evalAll(array_map(static fn (Node\Arg $argument) => $argument->value, $expr->args), $env, $frame, fn (array $terms, Env $env) => $this->builtin($name, $terms, $expr, $env, $frame, static fn (Term $term) => $k($term, $env)));
    }

    /**
     * @param list<Term> $terms
     * @param \Closure(Term): Tree $k
     */
    private function builtin(string $name, array $terms, Expr\FuncCall $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        $kinds = match ($name) {
            'count', 'sizeof', 'array_sum', 'array_values', 'array_reverse', 'array_is_list' => [Kind::List],
            'in_array' => count($terms) === 3 ? [null, Kind::List, Kind::Bool] : [null, Kind::List],
            'array_key_exists' => [null, Kind::List],
            'array_slice' => count($terms) === 3 ? [Kind::List, Kind::Int, Kind::Int] : [Kind::List, Kind::Int],
            'array_merge' => array_fill(0, max(1, count($terms)), Kind::List),
            'intdiv', 'range' => [Kind::Int, Kind::Int],
            'abs' => [Kind::Int],
            'min', 'max' => array_fill(0, max(2, count($terms)), Kind::Int),
            'array_fill' => [Kind::Int, Kind::Int, null],
            'is_null' => [null],
            default => throw $this->unsupported($expr, $frame, "The function {$name}() is not one the translation knows" . match ($name) {
                'ceil', 'floor', 'round' => '. TLA+ has no floating-point numbers; to divide integers, use intdiv()',
                'time', 'microtime', 'hrtime', 'date' => ': the model has no clock. Pass the time as a parameter',
                default => '',
            }),
        };
        if (count($kinds) !== count($terms)) {
            throw $this->unsupported($expr, $frame, "With this number of arguments, {$name}() is not supported");
        }
        $go = function (int $index, array $ready) use (&$go, $kinds, $terms, $name, $expr, $line, $env, $frame, $k): Tree {
            if (!isset($terms[$index])) {
                return $name === 'intdiv'
                    ? $this->divide('PhpDiv', $ready[0], $ready[1], $line, $env, $frame, $k)
                    : $k($this->builtinValue($name, $ready, $expr, $frame));
            }
            return $kinds[$index] === null
                ? $go($index + 1, [...$ready, $terms[$index]])
                : $this->need($terms[$index], $kinds[$index], $line, $env, $frame, static fn (Term $term) => $go($index + 1, [...$ready, $term]));
        };
        return $go(0, []);
    }

    /** @param list<Term> $terms */
    private function builtinValue(string $name, array $terms, Expr\FuncCall $expr, Frame $frame): Term
    {
        $first = $terms[0];
        $kind = $first->type->kind;
        $listOnly = function (Term $term) use ($expr, $frame): Term {
            return $term->type->kind === Kind::Map
                ? throw $this->unsupported($expr, $frame, 'On a map its result depends on the order of the keys, which the model does not keep')
                : $term;
        };
        switch ($name) {
            case 'count':
            case 'sizeof':
                return Term::int($kind === Kind::Map ? 'Cardinality(DOMAIN ' . Tla::wrap($first->text) . ')' : ($kind === Kind::EmptyArray ? '0' : "Len({$first->text})"));
            case 'array_sum':
                if ($kind === Kind::EmptyArray) {
                    return Term::int('0');
                }
                if ($first->type->value?->kind !== Kind::Int || $first->type->value->nullable) {
                    throw $this->unsupported($expr, $frame, 'It sums values that are not integers');
                }
                return Term::int($kind === Kind::Map
                    ? $this->helper('PhpSumOver') . "({$first->text}, DOMAIN " . Tla::wrap($first->text) . ')'
                    : $this->helper('PhpSum') . "({$first->text})");
            case 'array_values':
                return $listOnly($first);
            case 'array_is_list':
                return Term::bool($listOnly($first) === $first ? 'TRUE' : 'FALSE');
            case 'array_reverse':
                return $kind === Kind::EmptyArray ? $first : new Term($this->helper('PhpReverse') . "({$listOnly($first)->text})", $first->type);
            case 'array_slice':
                if ($kind === Kind::EmptyArray) {
                    return $first;
                }
                $length = $terms[2]->text ?? "Len({$first->text})";
                return new Term($this->helper('PhpSlice') . "({$listOnly($first)->text}, {$terms[1]->text}, {$length})", $first->type);
            case 'array_merge':
                $type = $first->type;
                $texts = [];
                foreach ($terms as $term) {
                    $type = $type->join($listOnly($term)->type) ?? throw $this->unsupported($expr, $frame, "It mixes {$type} and {$term->type}");
                    if ($term->text !== '<<>>') {
                        $texts[] = Tla::wrap($term->text);
                    }
                }
                return new Term($texts === [] ? '<<>>' : implode(' \o ', $texts), $type);
            case 'in_array':
                if ($terms[1]->type->kind === Kind::EmptyArray) {
                    return Term::bool('FALSE');
                }
                $strict = $terms[2]->text ?? 'FALSE';
                if ($strict !== 'TRUE' && $strict !== 'FALSE') {
                    throw $this->unsupported($expr, $frame, 'Its third argument must be a literal');
                }
                $index = $this->names->addLocal('i');
                $array = Tla::wrap($terms[1]->text);
                $equal = $this->equals(new Term("{$array}[{$index}]", $terms[1]->type->value ?? $first->type), $first, $strict === 'TRUE', $expr, $frame);
                return Term::bool("\\E {$index} \\in DOMAIN {$array} : {$equal->text}");
            case 'array_key_exists':
                return $terms[1]->type->kind === Kind::EmptyArray ? Term::bool('FALSE') : $this->locate($terms[1], $first, $expr, $frame)[0];
            case 'abs':
                return Term::int($this->helper('PhpAbs') . "({$first->text})");
            case 'min':
            case 'max':
                $helper = $this->helper($name === 'min' ? 'PhpMin' : 'PhpMax');
                $text = array_shift($terms)->text;
                foreach ($terms as $term) {
                    $text = "{$helper}({$text}, {$term->text})";
                }
                return Term::int($text);
            case 'range':
                return new Term($this->helper('PhpRange') . "({$first->text}, {$terms[1]->text})", Type::listOf(Type::of(Kind::Int)));
            case 'array_fill':
                if ($first->text !== '0' || preg_match('/^\d+$/', $terms[1]->text) !== 1) {
                    throw $this->unsupported($expr, $frame, 'Only array_fill(0, <a literal count>, ...) is supported');
                }
                return new Term('[' . $this->names->addLocal('i') . " \\in 1..{$terms[1]->text} |-> {$terms[2]->text}]", Type::listOf($terms[2]->type));
            case 'is_null':
                return $kind === Kind::Null ? Term::bool('TRUE') : ($first->type->nullable ? self::isNull($first) : Term::bool('FALSE'));
        }
        throw new \LogicException("No translation for {$name}");
    }

    /**
     * array_map and array_filter with an arrow function; `array_values` stands
     * for array_values(array_filter(...)).
     *
     * @param \Closure(Term, Env): Tree $k
     */
    private function mapOrFilter(string $name, Expr\FuncCall $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $values = array_map(static fn (Node $argument) => $argument instanceof Node\Arg ? $argument->value : null, $expr->args);
        [$array, $function] = $name === 'array_map' ? [$values[1] ?? null, $values[0] ?? null] : [$values[0] ?? null, $values[1] ?? null];
        if (count($values) !== 2 || $array === null || !$function instanceof Expr\ArrowFunction || count($function->params) !== 1
            || $function->byRef || $function->params[0]->byRef || $function->params[0]->variadic || !$function->params[0]->var instanceof Expr\Variable || !is_string($function->params[0]->var->name)) {
            throw $this->unsupported($expr, $frame, 'Pass one array and an arrow function with one parameter');
        }
        $parameter = $function->params[0]->var->name;
        return $this->eval($array, $env, $frame, fn (Term $array, Env $env) => $this->need($array, Kind::List, $expr->getStartLine(), $env, $frame, function (Term $array) use ($name, $expr, $function, $parameter, $env, $frame, $k): Tree {
            if ($array->type->kind === Kind::EmptyArray) {
                return $k($array, $env);
            }
            $element = $array->type->value ?? throw new \LogicException('An array without a value type');
            $this->checkCallbackType($function, $element, $frame);
            $isList = $array->type->kind === Kind::List;
            $source = Tla::wrap($array->text);
            $apply = fn (string $text): Term => $this->straight($function->expr, $env->withLocal($parameter, new Term($text, $element)), $frame)
                ?? throw $this->unsupported($function, $frame, 'A callback must not throw, read a key that may be undefined, or change anything');
            if ($name === 'array_map') {
                $key = $this->names->addLocal($isList ? 'i' : 'key');
                $value = $apply("{$source}[{$key}]");
                $type = $isList ? Type::listOf($value->type) : Type::map($array->type->key ?? $element, $value->type);
                return $k(new Term("[{$key} \\in DOMAIN {$source} |-> {$value->text}]", $type), $env);
            }
            $check = function (Term $keeps) use ($function, $frame): string {
                return $this->isBool($keeps, $function->expr, $frame) ? $keeps->text : throw $this->unsupported($function, $frame, 'It may return null');
            };
            if ($name === 'array_values') {
                if (!$isList) {
                    throw $this->unsupported($expr, $frame, 'The values of a map come in the order of its keys, which the model does not keep');
                }
                $value = $this->names->addLocal($parameter);
                return $k(new Term("SelectSeq({$array->text}, LAMBDA {$value} : {$check($apply($value))})", $array->type), $env);
            }
            // Filtering a list leaves its keys as they were, so the result is a map from positions.
            $all = $this->names->addLocal('key');
            $kept = $this->names->addLocal('key');
            $at = static fn (string $key) => $isList ? "{$source}[{$key} + 1]" : "{$source}[{$key}]";
            $domain = $isList ? "0..(Len({$array->text}) - 1)" : "DOMAIN {$source}";
            $type = $isList ? Type::map(Type::of(Kind::Int), $element) : $array->type;
            return $k(new Term("[{$kept} \\in {{$all} \\in {$domain} : {$check($apply($at($all)))}} |-> {$at($kept)}]", $type), $env);
        }));
    }

    private function checkCallbackType(Expr\ArrowFunction $function, Type $element, Frame $frame): void
    {
        $declared = $function->params[0]->type;
        $isNullable = $declared instanceof Node\NullableType;
        $declared = $isNullable ? $declared->type : $declared;
        $isRight = match (true) {
            $declared === null => true,
            $declared instanceof Node\Identifier => match ($declared->toLowerString()) {
                'int' => $element->kind === Kind::Int,
                'bool' => $element->kind === Kind::Bool,
                'string' => $element->kind === Kind::String,
                'array' => $element->isArray(),
                'mixed' => true,
                default => false,
            },
            $declared instanceof Node\Name => $element->kind === Kind::Enum && $this->findClass($declared, $frame) === $element->enum,
            default => false,
        };
        if (!$isRight || ($element->nullable && !$isNullable && $declared !== null)) {
            throw $this->unsupported($function, $frame, "Its parameter gets {$element}");
        }
    }

    // Changes

    /**
     * A whole statement: an assignment, a call whose result is not used, or any other expression.
     *
     * @param \Closure(Env): Tree $k
     */
    private function effect(Expr $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        if ($expr instanceof Expr\Assign) {
            return $this->target($expr->var, $env, $frame, fn (array $keys, Env $env) => $this->evalOrPop($expr->expr, $env, $frame, fn (Term $term, Env $env) => $this->assign($expr->var, $keys, $term, $line, $env, $frame, $k)));
        }
        if ($expr instanceof Expr\AssignOp\Coalesce) {
            [$condition] = $this->find($expr->var, $env, $frame);
            $holes = [];
            $end = static function (Env $env) use (&$holes): Tree {
                return $holes[] = new Hole($env);
            };
            $tree = $this->branch($condition, $env, $end, fn (Env $env) => $this->target($expr->var, $env, $frame, fn (array $keys, Env $env) => $this->eval($expr->expr, $env, $frame, fn (Term $term, Env $env) => $this->assign($expr->var, $keys, $term, $line, $env, $frame, $end))));
            return $this->join($tree, $holes, $env, static fn (Env $env) => $k($env));
        }
        if ($expr instanceof Expr\AssignOp) {
            $operator = match (true) {
                $expr instanceof Expr\AssignOp\Plus => '+',
                $expr instanceof Expr\AssignOp\Minus => '-',
                $expr instanceof Expr\AssignOp\Mul => '*',
                $expr instanceof Expr\AssignOp\Mod => '%',
                $expr instanceof Expr\AssignOp\Pow => '**',
                $expr instanceof Expr\AssignOp\Div => throw $this->unsupported($expr, $frame, 'Division may give a float; use intdiv()'),
                $expr instanceof Expr\AssignOp\Concat => throw $this->unsupported($expr, $frame, 'Strings can be compared and stored, not built'),
                default => throw $this->unsupported($expr, $frame),
            };
            return $this->target($expr->var, $env, $frame, fn (array $keys, Env $env) => $this->eval($expr->expr, $env, $frame, fn (Term $right, Env $env) => $this->change($expr->var, $keys, $operator, $right, $expr, $env, $frame, $k)));
        }
        if ($expr instanceof Expr\PreInc || $expr instanceof Expr\PostInc || $expr instanceof Expr\PreDec || $expr instanceof Expr\PostDec) {
            $operator = $expr instanceof Expr\PreInc || $expr instanceof Expr\PostInc ? '+' : '-';
            return $this->target($expr->var, $env, $frame, fn (array $keys, Env $env) => $this->change($expr->var, $keys, $operator, Term::int('1'), $expr, $env, $frame, $k));
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && in_array($expr->name->toLowerString(), ['array_push', 'array_unshift'], true)) {
            return $this->push($expr, $env, $frame, $k);
        }
        return $this->evalOrPop($expr, $env, $frame, static fn (Term $_term, Env $env) => $k($env));
    }

    /** Evaluates an expression that is a whole right side, where array_pop may also change a variable. */
    private function evalOrPop(Expr $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        return $expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && in_array($expr->name->toLowerString(), ['array_pop', 'array_shift'], true) && isset($expr->args[0])
            ? $this->pop($expr, $env, $frame, $k)
            : $this->eval($expr, $env, $frame, $k);
    }

    /**
     * Evaluates the keys of `$x[..][..]`; null stands for `[]`.
     *
     * @param \Closure(list<Term|null>, Env): Tree $k
     */
    private function target(Expr $target, Env $env, Frame $frame, \Closure $k): Tree
    {
        $root = Assignments::getRoot($target);
        if ($root === null || $root === [false, 'this']) {
            throw $this->unsupported($target, $frame, 'Only variables, properties of $this and their elements can be assigned');
        }
        $dims = [];
        for ($expr = $target; $expr instanceof Expr\ArrayDimFetch; $expr = $expr->var) {
            array_unshift($dims, $expr->dim);
        }
        $go = function (int $index, array $keys, Env $env) use (&$go, $dims, $frame, $k): Tree {
            if (!array_key_exists($index, $dims)) {
                return $k($keys, $env);
            }
            return $dims[$index] === null
                ? $go($index + 1, [...$keys, null], $env)
                : $this->eval($dims[$index], $env, $frame, static fn (Term $key, Env $env) => $go($index + 1, [...$keys, $key], $env));
        };
        return $go(0, [], $env);
    }

    /**
     * What a target holds now, before `+=` or array_push changes it.
     *
     * @param list<Term|null> $keys
     * @param \Closure(Term): Tree $k
     */
    private function current(Expr $target, array $keys, Env $env, Frame $frame, \Closure $k): Tree
    {
        [$isProperty, $name] = Assignments::getRoot($target) ?? throw new \LogicException('Not a target');
        $line = $target->getStartLine();
        $term = ($isProperty ? $env->properties : $env->locals)[$name]
            ?? throw $this->error(($isProperty ? '$this->' : '$') . "{$name} may not have a value here", $line, $frame);
        $go = function (Term $term, array $keys, Env $env) use (&$go, $target, $line, $frame, $k): Tree {
            $term = $this->known($term, $env);
            if ($keys === []) {
                return $k($term);
            }
            $key = array_shift($keys) ?? throw $this->unsupported($target, $frame);
            return $this->need($term, Kind::List, $line, $env, $frame, function (Term $array) use (&$go, $key, $keys, $target, $env, $line, $frame): Tree {
                if ($array->type->kind === Kind::EmptyArray) {
                    return $this->stop('this key is undefined, the array is empty', $line, $frame);
                }
                [$exists, $element] = $this->locate($array, $key, $target, $frame);
                return $this->branch($exists, $env, static fn (Env $env) => $go($element, $keys, $env), fn () => $this->stop('undefined array key in ' . self::show($target), $line, $frame));
            });
        };
        return $go($term, $keys, $env);
    }

    /**
     * `$target op= $right`: PHP evaluates the right side before it reads the target.
     *
     * @param list<Term|null> $keys
     * @param \Closure(Env): Tree $k
     */
    private function change(Expr $target, array $keys, string $operator, Term $right, Expr $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $expr->getStartLine();
        $go = fn (Env $env) => $this->current($target, $keys, $env, $frame, fn (Term $left) => $this->operate($operator, $left, $right, $expr, $env, $frame, fn (Term $term) => $this->assign($target, $keys, $term, $line, $env, $frame, $k)));
        if ($operator !== '%' || $keys !== [] || Assignments::getRoot($target)[0] !== true) {
            return $go($env);
        }
        // PHP 8.5 throws on `$this->x %= 0` but leaves 0 in a typed property, unlike `$this->x = $this->x % 0`.
        return $this->need($right, Kind::Int, $line, $env, $frame, fn (Term $right) => $this->branch(
            self::isZero($right),
            $env,
            fn () => $this->stop('the divisor is 0; PHP throws, but some versions set the property to 0 first. Write $x = $x % $y', $line, $frame),
            $go,
        ));
    }

    /**
     * @param list<Term|null> $keys
     * @param \Closure(Env): Tree $k
     */
    private function assign(Expr $target, array $keys, Term $term, int $line, Env $env, Frame $frame, \Closure $k): Tree
    {
        [$isProperty, $name] = Assignments::getRoot($target) ?? throw new \LogicException('Not a target');
        if ($term->type->kind === Kind::This) {
            throw $this->error('$this cannot be stored', $line, $frame);
        }
        if (!$isProperty) {
            if ($keys === []) {
                return $this->bind($name, $term, static fn (Term $term) => $k($env->withLocal($name, $term)));
            }
            $array = $env->locals[$name] ?? throw $this->error("\${$name} may be undefined here; assign [] to it first", $line, $frame);
            return $this->store($this->known($array, $env), $keys, $term, $target, $env, $frame, fn (Term $array) => $this->bind($name, $array, static fn (Term $array) => $k($env->withLocal($name, $array))));
        }
        $property = $frame->class->properties[$name] ?? throw $this->error("{$frame->class->shortName} does not declare the property \${$name}", $line, $frame);
        $current = $env->properties[$name] ?? null;
        if ($property->isReadonly && $current !== null) {
            $note = "{$frame->class->file}:{$line}: this always throws an Error, because \${$name} is readonly";
            if (!in_array($note, $this->notes, true)) {
                $this->notes[] = $note;
            }
            return $this->throwing('Error', $env, $line, $frame);
        }
        $save = fn (Term $term) => $this->convert($term, $property->type, "The property \${$name}", $line, $env, $frame, fn (Term $term) => $this->bind($name, $term, static fn (Term $term) => $k($env->withProperty($name, $term))));
        return $keys === []
            ? $save($term)
            : $this->store($this->known($current ?? throw $this->error("The property \${$name} may not be initialized here", $line, $frame), $env), $keys, $term, $target, $env, $frame, $save);
    }

    /**
     * The array with one element changed, inside other arrays when there are several keys.
     *
     * @param non-empty-list<Term|null> $keys
     * @param \Closure(Term): Tree $k
     */
    private function store(Term $array, array $keys, Term $term, Expr $target, Env $env, Frame $frame, \Closure $k): Tree
    {
        $line = $target->getStartLine();
        return $this->need($array, Kind::List, $line, $env, $frame, function (Term $array) use ($keys, $term, $target, $env, $line, $frame, $k): Tree {
            $key = array_shift($keys);
            $type = $array->type;
            $element = $type->value;
            $put = function (Term $value) use ($array, $type, $key, $element, $target, $env, $line, $frame, $k): Tree {
                if ($element === null) {
                    $type = $key === null ? Type::listOf($value->type) : Type::map(Type::of($key->type->kind), $value->type);
                    if ($key !== null && $key->type->kind !== Kind::Int && $key->type->kind !== Kind::String) {
                        throw $this->unsupported($target, $frame, 'Keys must be integers or strings');
                    }
                } elseif (!$element->accepts($value->type)) {
                    throw $this->error("An element of {$type} gets {$value->type}", $line, $frame);
                }
                $write = fn (Term $value) => $this->write($array, $type, $key, $value, $target, $env, $frame, $k);
                return $value->type->nullable && $element !== null && !$element->nullable
                    ? ($value->type->kind === Kind::Null
                        ? $this->stop("null is stored in {$type}", $line, $frame)
                        : $this->branch(self::isNull($value), $env, fn () => $this->stop("null is stored in {$type}", $line, $frame), static fn () => $write($value)))
                    : $write($value);
            };
            if ($keys === []) {
                return $put($term);
            }
            // `$x[$key][..] = ...` creates the inner array when the key is new.
            if ($key === null || $element === null) {
                return $this->store(new Term('<<>>', Type::of(Kind::EmptyArray)), $keys, $term, $target, $env, $frame, $put);
            }
            [$exists, $inner] = $this->locate($array, $key, $target, $frame);
            if (!$inner->type->isArray()) {
                throw $this->unsupported($target, $frame, "An element of {$type} is not an array");
            }
            $inner = $this->known($inner, $env);
            if (($env->facts[$exists->text] ?? null) !== true) {
                $inner = new Term("IF {$exists->text} THEN {$inner->text} ELSE <<>>", $inner->type);
            }
            return $this->store($inner, $keys, $term, $target, $env, $frame, $put);
        });
    }

    /** @param \Closure(Term): Tree $k */
    private function write(Term $array, Type $type, ?Term $key, Term $value, Expr $target, Env $env, Frame $frame, \Closure $k): Tree
    {
        $name = Tla::wrap($array->text);
        if ($type->kind === Kind::Map) {
            if ($key === null) {
                throw $this->unsupported($target, $frame, 'The key that [] gives in a map depends on keys used before; write the key');
            }
            $this->checkKey($type, $key, $target, $frame);
            $pair = Tla::wrap($key->text) . ' :> ' . Tla::wrap($value->text);
            return $k(new Term($array->text === '<<>>' ? $pair : "({$pair}) @@ {$name}", $type));
        }
        if ($key === null) {
            return $k(new Term($array->text === '<<>>' ? Tla::tuple([$value->text]) : "Append({$array->text}, {$value->text})", $type));
        }
        $this->checkKey($type, $key, $target, $frame);
        $replace = "[{$name} EXCEPT ![" . Tla::shift($key->text, 1) . "] = {$value->text}]";
        if (($env->facts[self::isIndex($key->text, $array)->text] ?? null) === true) {
            return $k(new Term($replace, $type));
        }
        return $this->branch(
            Term::bool(Tla::wrap($key->text) . " \\in 0..Len({$array->text})"),
            $env,
            static fn () => $k(new Term('IF ' . Tla::wrap($key->text) . " = Len({$array->text}) THEN Append({$array->text}, {$value->text}) ELSE {$replace}", $type)),
            fn () => $this->stop('this key leaves a gap, so the array is no longer a list', $target->getStartLine(), $frame),
        );
    }

    /**
     * @param array<Expr> $targets
     * @param \Closure(Env): Tree $k
     */
    private function unset(array $targets, Env $env, Frame $frame, \Closure $k): Tree
    {
        $target = array_shift($targets);
        if ($target === null) {
            return $k($env);
        }
        $holes = [];
        $end = static function (Env $env) use (&$holes): Tree {
            return $holes[] = new Hole($env);
        };
        $tree = $this->unsetOne($target, $env, $frame, $end);
        return $this->join($tree, $holes, $env, fn (Env $env) => $this->unset($targets, $env, $frame, $k));
    }

    /** @param \Closure(Env): Tree $next */
    private function unsetOne(Expr $target, Env $env, Frame $frame, \Closure $next): Tree
    {
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            return $next($env->withLocals(array_diff_key($env->locals, [$target->name => true])));
        }
        if (!$target instanceof Expr\ArrayDimFetch) {
            throw $this->unsupported($target, $frame, 'Only elements of arrays and variables can be unset');
        }
        return $this->target($target, $env, $frame, function (array $keys, Env $env) use ($target, $frame, $next): Tree {
            $line = $target->getStartLine();
            $key = array_pop($keys);
            if ($key === null) {
                throw $this->unsupported($target, $frame);
            }
            $remove = fn (Term $array, Env $env) => $this->need($array, Kind::List, $line, $env, $frame, function (Term $array) use ($key, $keys, $target, $line, $env, $frame, $next): Tree {
                if ($array->type->kind === Kind::EmptyArray) {
                    return $next($env);
                }
                if ($array->type->kind === Kind::List) {
                    throw $this->unsupported($target, $frame, "It leaves a gap in {$array->type}; use array_values(array_filter(...)) or declare array<int, T>");
                }
                $this->checkKey($array->type, $key, $target, $frame);
                $name = Tla::wrap($array->text);
                $kept = $this->names->addLocal('kept');
                $term = new Term("[{$kept} \\in DOMAIN {$name} \\ {{$key->text}} |-> {$name}[{$kept}]]", $array->type);
                return $this->assign($target->var, $keys, $term, $line, $env, $frame, $next);
            });
            if ($keys === []) {
                return $this->current($target->var, [], $env, $frame, static fn (Term $array) => $remove($array, $env));
            }
            // Nothing happens when an outer key is not there.
            [$there, $array] = $this->find($target->var, $env, $frame);
            return $this->branch($there, $env, static fn (Env $env) => $remove($array, $env), $next);
        });
    }

    /** @param \Closure(Env): Tree $k */
    private function push(Expr\FuncCall $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        $values = array_map(fn (Node $argument) => $argument instanceof Node\Arg && !$argument->unpack && $argument->name === null ? $argument->value : throw $this->unsupported($expr, $frame), $expr->args);
        $target = array_shift($values) ?? throw $this->unsupported($expr, $frame);
        $line = $expr->getStartLine();
        $isPush = $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'array_push';
        return $this->target($target, $env, $frame, fn (array $keys, Env $env) => $this->evalAll($values, $env, $frame, fn (array $terms, Env $env) => $this->current($target, $keys, $env, $frame, fn (Term $array) => $this->need($array, Kind::List, $line, $env, $frame, function (Term $array) use ($terms, $isPush, $target, $keys, $expr, $line, $env, $frame, $k): Tree {
            $element = $array->type->value;
            foreach ($terms as $term) {
                if ($array->type->kind === Kind::Map || $term->type->nullable && $element?->nullable === false || ($element !== null && !$element->accepts($term->type))) {
                    throw $this->unsupported($expr, $frame, "It adds {$term->type} to {$array->type}");
                }
                $element ??= $term->type;
            }
            if ($element === null) {
                return $k($env);
            }
            $added = Tla::tuple(array_map(static fn (Term $term) => $term->text, $terms));
            $name = Tla::wrap($array->text);
            $term = new Term($isPush ? "{$name} \\o {$added}" : "{$added} \\o {$name}", Type::listOf($element));
            return $this->assign($target, $keys, $term, $line, $env, $frame, $k);
        }))));
    }

    /**
     * array_pop and array_shift: go on with the element, or null when there is none.
     *
     * @param \Closure(Term, Env): Tree $k
     */
    private function pop(Expr\FuncCall $expr, Env $env, Frame $frame, \Closure $k): Tree
    {
        if (count($expr->args) !== 1 || !$expr->args[0] instanceof Node\Arg) {
            throw $this->unsupported($expr, $frame);
        }
        $target = $expr->args[0]->value;
        $line = $expr->getStartLine();
        $isPop = $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'array_pop';
        return $this->target($target, $env, $frame, fn (array $keys, Env $env) => $this->current($target, $keys, $env, $frame, fn (Term $array) => $this->need($array, Kind::List, $line, $env, $frame, function (Term $array) use ($isPop, $target, $keys, $expr, $line, $env, $frame, $k): Tree {
            if ($array->type->kind === Kind::Map) {
                throw $this->unsupported($expr, $frame, 'Which element of a map it takes depends on the order of the keys, which the model does not keep');
            }
            if ($array->type->kind === Kind::EmptyArray || $array->type->value === null) {
                return $k(new Term('null', Type::of(Kind::Null)), $env);
            }
            return $this->choose(fn (\Closure $give) => $this->bind('items', $array, function (Term $array) use ($isPop, $target, $keys, $line, $env, $frame, $give): Tree {
                $s = $array->text;
                $element = $array->type->value ?? throw new \LogicException('An array without a value type');
                return $this->branch(
                    Term::bool("{$s} = <<>>"),
                    $env,
                    static fn (Env $env) => $give(new Term('null', Type::of(Kind::Null)), $env),
                    fn (Env $env) => $this->assign(
                        $target,
                        $keys,
                        new Term($isPop ? "SubSeq({$s}, 1, Len({$s}) - 1)" : "Tail({$s})", $array->type->withNullable(false)),
                        $line,
                        $env,
                        $frame,
                        static fn (Env $env) => $give(new Term($isPop ? "{$s}[Len({$s})]" : "{$s}[1]", $element), $env),
                    ),
                );
            }), $env, $line, $frame, $k);
        })));
    }
}
