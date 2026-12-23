<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Reads from the text of a method what it does to the database and the queue, and in which order. It goes by the names that frameworks give to
 * their methods, and follows calls to other classes of the project. That is a guess, good enough to say where to look first.
 */
final class EffectReader
{
    private const int DEPTH = 5;
    /** After so many methods, one that was read before is not read again. */
    private const int PATIENCE = 300;
    /** With more effects than these, a method is told without the ways through it. */
    private const int MOST = 2_000;
    private const array READS = ['find', 'findone', 'findoneby', 'findby', 'findall', 'findorfail', 'findmany', 'findornew', 'first', 'firstorfail', 'firstwhere', 'firstornew', 'exists', 'doesntexist', 'count', 'sum', 'max', 'min', 'avg', 'value', 'pluck', 'get', 'all', 'one', 'sole', 'paginate', 'refresh', 'fresh', 'getresult', 'getoneornullresult', 'getsingleresult', 'getsinglescalarresult', 'getarrayresult', 'getscalarresult', 'toiterable', 'fetch', 'fetchall', 'fetchcolumn', 'fetchassociative', 'fetchallassociative', 'fetchone', 'fetchnumeric', 'fetchfirstcolumn', 'queryone', 'queryall', 'queryscalar', 'getrow', 'getrowarray', 'getresultarray', 'lazy', 'cursor', 'chunk', 'chunkbyid', 'matching', 'current', 'fetchobject', 'fetch_assoc', 'fetch_row', 'fetch_all', 'fetch_object', 'fetch_column'];
    /** Whoever has them, they write. */
    private const array WRITES = ['flush', 'save', 'savequietly', 'saveorfail', 'savemany', 'updateorcreate', 'updateorinsert', 'firstorcreate', 'createorfirst', 'insertgetid', 'insertorignore', 'upsert', 'executestatement', 'increment', 'decrement', 'syncwithoutdetaching', 'forcedelete', 'deleteall', 'updateall', 'updateallcounters', 'updatecounters', 'updatequietly', 'updateexistingpivot', 'insertbatch', 'updatebatch'];
    /** They write when a query or a record has them. */
    private const array QUERY_WRITES = ['update', 'delete', 'insert', 'create', 'createmany', 'createquietly', 'sync', 'attach', 'detach', 'batchinsert', 'updateorfail', 'deleteorfail', 'touch'];
    private const array QUERIES = ['createquerybuilder', 'getrepository', 'createquery', 'createnativequery', 'createcommand', 'where', 'wherein', 'andwhere', 'wherekey', 'newquery', 'query', 'prepare', 'table', 'whereid', 'getquery', 'wherehas', 'latest', 'orderby', 'preparestatementforsqlobject'];
    private const string QUERY_NAME = '/(^(qb|q|em|query|builder|manager|entitymanager|conn|connection|db|database|pdo|stmt|statement|command|sql|model|gateway|mysqli|link)$|(repo(sitory)?|model|gateway|table)$|query$|queryBuilder$)/i';
    private const string QUERY_TYPE = '~(^PDO(Statement)?$|EntityManager(Interface)?$|ObjectManager$|ManagerRegistry$|Doctrine\\\\DBAL\\\\Connection$|Repository(Interface)?$|QueryBuilder$|ConnectionInterface$|\\\\Connection$|EntityRepository$|Database$|^mysqli|Laminas\\\\Db\\\\(Adapter|TableGateway|Sql)\\\\|^CodeIgniter\\\\Model$|^Cake\\\\ORM\\\\Table$)~i';
    private const string OUTSIDE = '~^(Illuminate\\\\Support\\\\Facades\\\\Http$|Symfony\\\\Contracts\\\\HttpClient|GuzzleHttp|Psr\\\\Http\\\\Client|Stripe\\\\|MercadoPago\\\\|PayPal|Aws\\\\)~i';

    /** @var array<string, list<Effect>> */
    private array $known = [];
    /** @var array<string, array<string, bool>> the records that each method uses: whether it expects them to be there, and does not make them */
    private array $records = [];
    /** @var array<string, array<string, true>> the methods of the project that each one calls, in any depth */
    private array $calls = [];
    /** @var list<string> the methods being read, against endless recursion */
    private array $stack = [];
    /** @var array<string, list<Effect>> what was read of methods that call each other, while the same method is looked at */
    private array $partly = [];
    /** How many methods were read for the one that is looked at. */
    private int $count = 0;

    private bool $isCut = false;
    private string $class = '';
    private string $file = '';
    /** @var array<string, ?string> the classes of the properties */
    private array $properties = [];
    /** @var array<string, string> the classes of the variables */
    private array $types = [];
    /** @var array<string, true> variables with something that was read */
    private array $read = [];
    /** @var array<string, Expr> the texts that variables hold, such as SQL */
    private array $texts = [];
    /** @var array<string, list<string>> the SQL that each method sends, itself or by what it calls */
    private array $sql = [];
    /** @var list<Effect> */
    private array $effects = [];

    public function __construct(private readonly Sources $sources)
    {
    }

    /** @return list<Effect> */
    public function read(string $class, string $method): array
    {
        $key = strtolower("{$class}::{$method}");
        if (isset($this->known[$key])) {
            return $this->known[$key];
        }
        $found = $this->sources->findMethod($class, $method);
        if ($found === null || $found[0]->stmts === null) {
            return [];
        }
        if (in_array($key, $this->stack, true) || count($this->stack) >= self::DEPTH) {
            $this->isCut = true;
            return [];
        }
        if ($this->stack === []) {
            [$this->partly, $this->count] = [[], 0];
        }
        if (++$this->count > self::PATIENCE && isset($this->partly[$key])) {
            // Where many methods call each other there are too many ways through them to follow each.
            $this->isCut = true;
            return $this->partly[$key];
        }
        $wasCut = $this->isCut;
        $this->isCut = false;
        $saved = [$this->class, $this->file, $this->properties, $this->types, $this->read, $this->texts, $this->effects];
        $this->stack[] = $key;
        [$this->records[$key], $this->calls[$key], $this->sql[$key]] = [[], [], []];
        [$this->class, $this->file, $this->properties] = [$class, $this->sources->find($found[1])['file'], $this->sources->getPropertyTypes($class)];
        [$this->types, $this->read, $this->texts, $this->effects] = [[], [], [], []];
        foreach ($found[0]->params as $param) {
            $type = Sources::nameOf($param->type);
            if ($type !== null && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $this->types[$param->var->name] = $type;
                // Whoever calls it has read the record before.
                if ($this->sources->isRecord($type)) {
                    $this->read[$param->var->name] = true;
                    $this->useRecord($type);
                    $this->add('read', $param);
                }
            }
        }
        if ($this->sources->isRecord($class)) {
            $this->read['this'] = true;
        }
        $this->statements($found[0]->stmts);
        $result = Effect::measure($this->effects) > self::MOST ? Effect::shorten($this->effects) : $this->effects;
        array_pop($this->stack);
        [$this->class, $this->file, $this->properties, $this->types, $this->read, $this->texts, $this->effects] = $saved;
        // What was cut off by the depth or by recursion is not the whole of it.
        if (!$this->isCut || $this->stack === []) {
            $this->known[$key] = $result;
        } else {
            $this->partly[$key] = $result;
        }
        $this->isCut = $this->stack !== [] && ($this->isCut || $wasCut);
        return $result;
    }

    /** @return list<string> the records that a method uses, itself or by what it calls */
    public function getRecords(string $class, string $method): array
    {
        $this->read($class, $method);
        return array_map(strval(...), array_keys(array_filter($this->records[strtolower("{$class}::{$method}")] ?? [])));
    }

    /** @return list<string> */
    public function getCalls(string $class, string $method): array
    {
        return array_map(strval(...), array_keys($this->calls[strtolower("{$class}::{$method}")] ?? []));
    }

    /** @return list<string> the SQL that a method sends, as far as the code has it as text */
    public function getSql(string $class, string $method): array
    {
        $this->read($class, $method);
        return $this->sql[strtolower("{$class}::{$method}")] ?? [];
    }

    private function useRecord(string $class, bool $isThere = true): void
    {
        $name = $this->sources->find($class)['name'] ?? null;
        foreach ($name === null ? [] : $this->stack as $key) {
            $this->records[$key][$name] = $isThere && ($this->records[$key][$name] ?? true);
        }
    }

    /** @param list<list<Effect>> $paths */
    private function add(string $kind, Node $node, string $text = '', array $paths = [], array $ends = []): void
    {
        $this->effects[] = new Effect($kind, $this->file, $node->getStartLine(), $text, $paths, $ends);
    }

    /** @param array<Stmt> $statements */
    private function statements(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->statement($statement);
        }
    }

    /** @param array<Node> $nodes @return array{list<Effect>, bool} what they do, and whether they leave the method */
    private function apart(array $nodes): array
    {
        $saved = $this->effects;
        $this->effects = [];
        $isEnd = false;
        foreach ($nodes as $node) {
            $node instanceof Stmt ? $this->statement($node) : $this->expression($node);
            $isEnd = $isEnd || $node instanceof Stmt\Return_ || $node instanceof Stmt\Continue_ || ($node instanceof Stmt\Expression && ($node->expr instanceof Expr\Throw_ || $node->expr instanceof Expr\Exit_));
        }
        [$found, $this->effects] = [$this->effects, $saved];
        return [$found, $isEnd];
    }

    private function statement(Stmt $s): void
    {
        if ($s instanceof Stmt\If_) {
            $this->condition($s->cond);
            $ways = [$this->apart($s->stmts)];
            foreach ($s->elseifs as $other) {
                $this->condition($other->cond);
                $ways[] = $this->apart($other->stmts);
            }
            $ways[] = $s->else === null ? [[], false] : $this->apart($s->else->stmts);
            $this->add('branch', $s, '', array_column($ways, 0), array_column($ways, 1));
        } elseif ($s instanceof Stmt\Switch_) {
            $this->condition($s->cond);
            $ways = array_map(fn (Stmt\Case_ $case) => $this->apart($case->stmts), $s->cases);
            $this->add('branch', $s, '', [...array_column($ways, 0), []], [...array_column($ways, 1), false]);
        } elseif ($s instanceof Stmt\TryCatch) {
            $this->statements($s->stmts);
            $ways = array_map(fn (Stmt\Catch_ $catch) => $this->apart($catch->stmts), $s->catches);
            $this->add('branch', $s, '', [[], ...array_column($ways, 0)], [false, ...array_column($ways, 1)]);
            $this->statements($s->finally->stmts ?? []);
        } elseif ($s instanceof Stmt\Foreach_) {
            $this->expression($s->expr);
            if ($this->isRead($s->expr) && $s->valueVar instanceof Expr\Variable && is_string($s->valueVar->name)) {
                $this->read[$s->valueVar->name] = true;
                $record = $this->getRecordOf($s->expr);
                if ($record !== null) {
                    $this->types[$s->valueVar->name] = $record;
                }
            }
            $this->statements($s->stmts);
        } elseif ($s instanceof Stmt\Return_ && $s->expr !== null) {
            $this->expression($s->expr);
            $this->claim($s->expr);
        } elseif ($s instanceof Stmt\While_ || $s instanceof Stmt\Do_) {
            $this->condition($s->cond);
            $this->statements($s->stmts);
        } else {
            foreach ($s->getSubNodeNames() as $name) {
                foreach (is_array($s->$name) ? $s->$name : [$s->$name] as $node) {
                    if ($node instanceof Stmt && !$node instanceof Stmt\ClassLike && !$node instanceof Stmt\Function_) {
                        $this->statement($node);
                    } elseif ($node instanceof Expr) {
                        $this->expression($node);
                    }
                }
            }
        }
    }

    private function condition(Expr $e): void
    {
        $this->expression($e);
        if (!$this->claim($e) && !$this->comparesKeys($e) && $this->isRead($e)) {
            $this->add('decide', $e, $this->weigh($e));
        }
    }

    /** Whether it asks if two rows are the same one, which no other process changes. */
    private function comparesKeys(Expr $e): bool
    {
        $isKey = fn (Expr $one): bool => $one instanceof Expr\Variable
            ? ($type = $this->typeOf($one)) !== null && $this->sources->isRecord($type)
            : ($one instanceof Expr\PropertyFetch || $one instanceof Expr\MethodCall) && $one->name instanceof Node\Identifier && in_array($one->name->toLowerString(), ['id', 'getid', 'getkey'], true);
        return $e instanceof Expr\BinaryOp && preg_match('/^[!=]==?$/', $e->getOperatorSigil()) === 1 && $isKey($e->left) && $isKey($e->right);
    }

    /** Notes that an UPDATE with a condition has said by its number of rows whether it did it, when that is what an expression looks at. */
    private function claim(Expr $e): bool
    {
        while ($e instanceof Expr\BooleanNot || $e instanceof Expr\Cast || $e instanceof Expr\BinaryOp) {
            $e = $e instanceof Expr\BinaryOp ? ($e->left instanceof Node\Scalar || $e->left instanceof Expr\ConstFetch ? $e->right : $e->left) : $e->expr;
        }
        $last = $this->effects[array_key_last($this->effects) ?? 0] ?? null;
        $name = $e instanceof Expr\MethodCall && $e->name instanceof Node\Identifier ? $e->name->toLowerString() : '';
        if ($last?->kind !== 'write' || !in_array($name, ['update', 'delete', 'increment', 'decrement', 'execute', 'executestatement'], true)) {
            return false;
        }
        $conditions = [];
        for ($at = $e; $at instanceof Expr\MethodCall || $at instanceof Expr\StaticCall; $at = $at instanceof Expr\MethodCall ? $at->var : null) {
            if ($at->name instanceof Node\Identifier && preg_match('/^(and)?where(?!key)/i', $at->name->toString()) === 1 && !$at->isFirstClassCallable()) {
                $conditions[] = (new \PhpParser\PrettyPrinter\Standard())->prettyPrint($at->getArgs()) . ($at->name->toLowerString() === 'where' ? '' : $at->name->toString());
            }
        }
        $sql = $e instanceof Expr\MethodCall && !$e->isFirstClassCallable() ? $this->findSql($e->getArgs()) : null;
        array_push($conditions, ...($sql === null ? [] : (array) preg_split('/\bAND\b/i', (string) preg_replace('/^.*?\bWHERE\b/is', '', $sql))));
        // Which row it is about is no condition.
        $conditions = array_filter($conditions, static fn (string $text) => preg_match('/^\W*(\w+\.)?id\b/i', $text) !== 1);
        if ($conditions === []) {
            return false;
        }
        array_splice($this->effects, -1, 0, [new Effect('claim', $this->file, $e->getStartLine(), preg_grep('/version|updated_?at/i', $conditions) === [] ? '' : 'version')]);
        return true;
    }

    /** Whether a function tells the entity manager of something to save, or calls a method of a record that is no question. */
    private function changesRecords(Expr $function): bool
    {
        return (new NodeFinder())->findFirst([$function], fn (Node $node) => $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier
            && (in_array($node->name->toLowerString(), ['persist', 'remove'], true) || (preg_match('/^(get|is|has|can|count|to)/', $node->name->toString()) !== 1 && ($type = $this->typeOf($node->var)) !== null && $this->sources->isEntity($type)))) !== null;
    }

    /** What a condition asks: 'number' for a comparison of sizes, 'presence' for whether there is something at all, or else 'state'. */
    private function weigh(Expr $e): string
    {
        if ($e instanceof Expr\BinaryOp\BooleanAnd || $e instanceof Expr\BinaryOp\BooleanOr || $e instanceof Expr\BinaryOp\LogicalAnd || $e instanceof Expr\BinaryOp\LogicalOr) {
            $sides = [$this->isRead($e->left) ? $this->weigh($e->left) : 'presence', $this->isRead($e->right) ? $this->weigh($e->right) : 'presence'];
            return in_array('number', $sides, true) ? 'number' : (in_array('state', $sides, true) ? 'state' : 'presence');
        }
        if ($e instanceof Expr\BooleanNot) {
            return $this->weigh($e->expr);
        }
        if ($e instanceof Expr\BinaryOp\Smaller || $e instanceof Expr\BinaryOp\SmallerOrEqual || $e instanceof Expr\BinaryOp\Greater || $e instanceof Expr\BinaryOp\GreaterOrEqual) {
            return 'number';
        }
        $isNull = static fn (Expr $one): bool => $one instanceof Expr\ConstFetch && $one->name->toLowerString() === 'null';
        $isEmpty = $e instanceof Expr\BinaryOp && ($isNull($e->left) || $isNull($e->right));
        return $isEmpty || $e instanceof Expr\Variable || $e instanceof Expr\Instanceof_ || $e instanceof Expr\Isset_ || $e instanceof Expr\Empty_ || $e instanceof Expr\Assign ? 'presence' : 'state';
    }

    /** Whether an expression depends on something that was read. */
    private function isRead(Expr $e): bool
    {
        return (new NodeFinder())->findFirst([$e], fn (Node $node) => ($node instanceof Expr\Variable && is_string($node->name) && isset($this->read[$node->name]))
            || ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && ($this->isReadName($node) || $this->callReads($node)))
            || ($node instanceof Expr\FuncCall && (preg_match('/^(mysqli_fetch_|pg_fetch_)/', self::nameOfFunction($node)) === 1 || $this->callReads($node)))
            || ($node instanceof Expr\StaticCall && $node->name instanceof Node\Identifier && $node->class instanceof Node\Name && ($this->sources->isModel($node->class->toString()) || preg_match('/(^|\\\\)DB$/', $node->class->toString()) === 1))) !== null;
    }

    private function isReadName(Expr\MethodCall $e): bool
    {
        return $e->name instanceof Node\Identifier && in_array($e->name->toLowerString(), self::READS, true) && $this->isQuery($e->var);
    }

    private static function nameOfFunction(Expr\FuncCall $e): string
    {
        return $e->name instanceof Node\Name ? $e->name->toLowerString() : '';
    }

    private function callReads(Expr\MethodCall|Expr\FuncCall $e): bool
    {
        $target = $this->resolve($e);
        return $target !== null && Effect::readsSomething($this->read(...$target));
    }

    private function expression(?Node $e): void
    {
        if ($e === null || $e instanceof Stmt) {
            return;
        }
        if ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall || $e instanceof Expr\StaticCall) {
            $this->call($e);
            return;
        }
        if ($e instanceof Expr\FuncCall) {
            $this->callFunction($e);
            return;
        }
        if ($e instanceof Expr\Closure || $e instanceof Expr\ArrowFunction) {
            foreach ($e->params as $param) {
                $type = Sources::nameOf($param->type);
                if ($type !== null && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $this->types[$param->var->name] = $type;
                }
            }
            $e instanceof Expr\Closure ? $this->statements($e->stmts) : $this->expression($e->expr);
            return;
        }
        if (($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) && ($related = $this->getRelated($e)) !== null) {
            $this->useRecord($related);
        }
        if ($e instanceof Expr\New_ && $e->class instanceof Node\Name && $this->sources->isRecord($e->class->toString())) {
            $this->useRecord($e->class->toString(), false);
        }
        if ($e instanceof Expr\Ternary || $e instanceof Expr\Match_) {
            $this->condition($e->cond);
        }
        foreach ($e->getSubNodeNames() as $name) {
            foreach (is_array($e->$name) ? $e->$name : [$e->$name] as $node) {
                if ($node instanceof Node && !$node instanceof Stmt && !(($e instanceof Expr\Ternary || $e instanceof Expr\Match_) && $name === 'cond')) {
                    $this->expression($node);
                }
            }
        }
        if ($e instanceof Expr\BinaryOp\Coalesce && $e->right instanceof Expr\Throw_ && $this->isRead($e->left)) {
            $this->add('decide', $e, 'presence');
        }
        if ($e instanceof Expr\Assign && $e->var instanceof Expr\Variable && is_string($e->var->name)) {
            $name = $e->var->name;
            unset($this->read[$name], $this->texts[$name]);
            $isClaim = $this->claim($e->expr);
            $isText = $e->expr instanceof Node\Scalar\String_ || $e->expr instanceof Node\Scalar\InterpolatedString;
            if ($isText) {
                $this->texts[$name] = $e->expr;
            }
            // `$query = $pdo->prepare('SELECT ...')`: what it fetches later was read.
            $isQuery = $e->expr instanceof Expr\MethodCall && !$e->expr->isFirstClassCallable() && preg_match('/^\W*(SELECT|WITH)\s/i', (string) $this->findSql($e->expr->getArgs())) === 1;
            if (!$isClaim && ($isQuery || $this->isRead($e->expr))) {
                $this->read[$name] = true;
            }
            $type = match (true) {
                $e->expr instanceof Expr\New_ && $e->expr->class instanceof Node\Name => $e->expr->class->toString(),
                $e->expr instanceof Expr\StaticCall && $e->expr->class instanceof Node\Name && $this->sources->isModel($e->expr->class->toString()) => $e->expr->class->toString(),
                $e->expr instanceof Expr\PropertyFetch || $e->expr instanceof Expr\NullsafePropertyFetch => $this->getRelated($e->expr),
                default => $this->findRecordIn($e->expr) ?? $this->findReturned($e->expr),
            };
            if ($type !== null) {
                $this->types[$name] = $type;
            }
        }
        // `$account->balance -= 5`, `$account->balance = $account->balance - 5` and `$coupon->uses++` write back what was read, changed.
        $isChanged = ($e instanceof Expr\AssignOp || $e instanceof Expr\PostInc || $e instanceof Expr\PostDec || $e instanceof Expr\PreInc || $e instanceof Expr\PreDec)
            && $e->var instanceof Expr\PropertyFetch && $this->isRead($e->var);
        if ($isChanged || ($e instanceof Expr\Assign && $e->var instanceof Expr\PropertyFetch && $this->computes($e->expr))) {
            $this->add('compute', $e);
        }
    }

    private function findRecordIn(Expr $e): ?string
    {
        $found = (new NodeFinder())->findFirst([$e], fn (Node $node) => $node instanceof Expr\ClassConstFetch && $node->class instanceof Node\Name && $this->sources->isRecord($node->class->toString()));
        return $found instanceof Expr\ClassConstFetch && $found->class instanceof Node\Name ? $found->class->toString() : null;
    }

    /** The record that a repository or a method of the project gives, as `$orders->find($id) ?? throw ...` does. */
    private function findReturned(Expr $e): ?string
    {
        $e = $e instanceof Expr\BinaryOp\Coalesce ? $e->left : $e;
        $type = $e instanceof Expr\MethodCall && $e->name instanceof Node\Identifier ? $this->typeOf($e->var) : null;
        if ($type === null) {
            return null;
        }
        if (preg_match('/^find(OneBy\w*)?$/i', $e->name->name) === 1 && ($entity = $this->sources->getEntityOf($type)) !== null) {
            return $entity;
        }
        $target = $this->resolve($e);
        $returned = $target === null ? null : Sources::nameOf($this->sources->findMethod(...$target)[0]->returnType);
        return $returned !== null && $this->sources->isRecord($returned) ? $returned : null;
    }

    /** Whether it is a sum or a difference with something that was read. */
    private function computes(Expr $e): bool
    {
        return (new NodeFinder())->findFirst([$e], fn (Node $node) => ($node instanceof Expr\BinaryOp\Plus || $node instanceof Expr\BinaryOp\Minus) && $this->isRead($node)) !== null;
    }

    private function call(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $e): void
    {
        $static = $e instanceof Expr\StaticCall && $e->class instanceof Node\Name ? $e->class->toString() : null;
        if (!$e instanceof Expr\StaticCall) {
            $this->expression($e->var);
            if ($e->name instanceof Node\Identifier && $e->name->toLowerString() === 'aftercommit' && ($this->effects[array_key_last($this->effects) ?? 0]->kind ?? '') === 'send') {
                // It waits for the commit.
                array_pop($this->effects);
                return;
            }
        }
        if ($static !== null && $this->sources->isRecord($static)) {
            $this->useRecord($static);
        }
        $repository = $e instanceof Expr\MethodCall ? $this->typeOf($e->var) : null;
        if ($repository !== null && ($entity = $this->sources->getEntityOf($repository)) !== null) {
            $this->useRecord($entity);
        }
        $name = $e->name instanceof Node\Identifier ? $e->name->toLowerString() : '';
        $args = $e->isFirstClassCallable() ? [] : $e->getArgs();
        if (in_array($name, ['transaction', 'transactional', 'wrapintransaction'], true) && $args !== []) {
            $function = $args[0]->value;
            [$inside] = $this->apart([$function]);
            if ($name !== 'transaction' && $this->changesRecords($function) && !in_array('write', array_column(Effect::flatten($inside), 'kind'), true)) {
                // Doctrine flushes before it commits.
                $inside[] = new Effect('write', $this->file, $e->getStartLine(), self::show($e));
            }
            $this->add('transaction', $e, '', [$inside]);
            return;
        }
        $isLockUse = false;
        foreach ($args as $arg) {
            $isLockUse = $isLockUse || $this->isLockMode($arg->value) || ($arg->value instanceof Node\Scalar\String_ && preg_match('/^\s*FOR\s+UPDATE\b/i', $arg->value->value) === 1);
            if ($this->findRecordIn($arg->value) !== null) {
                $this->useRecord((string) $this->findRecordIn($arg->value));
            }
        }
        if ($isLockUse) {
            $this->add('lock', $e);
        }
        // `chunkById(100, function ($orders) {...})` and `each(fn ($order) => ...)` hand over what they read.
        if (in_array($name, ['chunk', 'chunkbyid', 'chunkbyiddesc', 'each', 'eachbyid', 'map'], true) && !$e instanceof Expr\StaticCall && ($this->isQuery($e->var) || $this->isRead($e->var))) {
            foreach ($args as $arg) {
                $given = $arg->value instanceof Expr\Closure || $arg->value instanceof Expr\ArrowFunction ? $arg->value->params[0]->var ?? null : null;
                if ($given instanceof Expr\Variable && is_string($given->name)) {
                    $this->read[$given->name] = true;
                    $record = $this->getRecordOf($e->var);
                    if ($record !== null) {
                        $this->types[$given->name] = $record;
                    }
                }
            }
        }
        foreach ($args as $arg) {
            $this->expression($arg->value);
        }
        $this->classify($e, $name, $static, $args);
    }

    /** A function of the project, an object that is called as one, or one of the functions of PHP for a database. */
    private function callFunction(Expr\FuncCall $e): void
    {
        $args = $e->isFirstClassCallable() ? [] : $e->getArgs();
        foreach ($args as $arg) {
            $this->expression($arg->value);
        }
        $name = self::nameOfFunction($e);
        $target = $this->resolve($e);
        if ($target !== null) {
            foreach ($this->stack as $caller) {
                $this->calls[$caller]["{$target[0]}::{$target[1]}"] = true;
            }
            array_push($this->effects, ...$this->read(...$target));
        } elseif (preg_match('/^(mysqli_(real_)?query|mysqli_prepare|mysqli_execute_query|pg_query(_params)?|pg_prepare)$/', $name) === 1) {
            $sql = $this->findSql(array_slice($args, count($args) > 1 ? 1 : 0));
            $sql === null || $this->send($sql, $e, "{$name}()");
        } elseif (in_array($name, ['mysqli_begin_transaction', 'mysqli_commit', 'mysqli_rollback'], true)) {
            $this->add($name === 'mysqli_begin_transaction' ? 'begin' : 'commit', $e);
        }
    }

    /** What SQL that is text does. */
    private function send(string $sql, Node $e, string $label): void
    {
        if (preg_match('/^\s*(BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK)\b/i', $sql, $match) === 1) {
            $this->add(in_array(strtoupper($match[1][0]), ['B', 'S'], true) ? 'begin' : 'commit', $e);
            return;
        }
        if (preg_match('/\bFOR\s+(NO\s+KEY\s+)?(UPDATE|SHARE)\b|pg_(try_)?advisory|GET_LOCK\s*\(/i', $sql) === 1) {
            $this->add('lock', $e);
        }
        foreach ($this->stack as $key) {
            $this->sql[$key][] = $sql;
        }
        $isWrite = preg_match('/\b(INSERT\s+(IGNORE\s+)?INTO|UPDATE\s+[\w`".\\\\]+(\s+\w+)?\s+SET|DELETE\s+FROM|DELETE\s+[\w\\\\]+\s|REPLACE\s+INTO|MERGE\s+INTO)\b/i', $sql) === 1;
        $this->add($isWrite ? 'write' : 'read', $e, $label);
    }

    private function isLockMode(Expr $e): bool
    {
        return $e instanceof Expr\ClassConstFetch && $e->class instanceof Node\Name && str_ends_with($e->class->toString(), 'LockMode') && $e->name instanceof Node\Identifier && $e->name->toString() !== 'NONE';
    }

    /** @param array<Node\Arg> $args */
    private function classify(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $e, string $name, ?string $static, array $args): void
    {
        $label = self::show($e);
        if (in_array($name, ['begintransaction', 'begin_transaction', 'transstart', 'transbegin', 'commit', 'rollback', 'rollbacktransaction', 'transcomplete', 'transcommit', 'transrollback'], true)) {
            $this->add(in_array($name, ['begintransaction', 'begin_transaction', 'transstart', 'transbegin'], true) ? 'begin' : 'commit', $e);
            return;
        }
        if (in_array($name, ['lockforupdate', 'sharedlock', 'createlock', 'acquire', 'forupdate', 'setlockmode'], true) || ($name === 'lock' && $static !== null) || ($name === 'epilog' && ($args[0]->value ?? null) instanceof Node\Scalar\String_ && stripos($args[0]->value->value, 'FOR UPDATE') !== false) || ($name === 'add' && $static !== null && str_ends_with($static, 'Cache'))) {
            $this->add('lock', $e, $name === 'acquire' || ($name === 'lock' && $static !== null && preg_match('/(^|\\\\)(Cache|Redis)$/', $static) === 1) ? 'outside' : '');
            return;
        }
        $target = $this->resolve($e);
        if ($target !== null) {
            foreach ($this->stack as $caller) {
                $this->calls[$caller]["{$target[0]}::{$target[1]}"] = true;
            }
            $found = $this->read(...$target);
            array_push($this->effects, ...$found);
            if ($found !== [] || !$this->sources->isRecord($target[0])) {
                return;
            }
        }
        $sql = $this->findSql($args);
        if ($sql !== null) {
            $this->send($sql, $e, $label);
            return;
        }
        if ($static !== null) {
            if ($name === 'dispatch' || $name === 'dispatchafterresponse') {
                if ($this->sources->isA($static, '~ShouldQueue$~') && !$this->sources->isA($static, '~AfterCommit$~')) {
                    $this->add('send', $e, $label);
                }
                return;
            }
            if (preg_match(self::OUTSIDE, $static) === 1) {
                $this->add('call', $e, $label);
                return;
            }
            $isModel = $this->sources->isModel($static) || in_array($static, ['self', 'static'], true) && $this->sources->isModel($this->class);
            if ($isModel || str_ends_with($static, '\\DB') || $static === 'DB') {
                if (in_array($name, self::WRITES, true) || in_array($name, [...self::QUERY_WRITES, 'destroy', 'statement', 'unprepared'], true)) {
                    $this->add('write', $e, $label);
                } elseif (in_array($name, [...self::READS, 'select', 'selectone', 'scalar'], true)) {
                    $this->add('read', $e, $label);
                }
            }
            return;
        }
        if (!$e instanceof Expr\MethodCall && !$e instanceof Expr\NullsafeMethodCall) {
            return;
        }
        // `prepare('UPDATE ...')->execute([$row['stock'] - 1])`: the sum is made before the statement is sent.
        if ($name === 'execute' && $args !== [] && $this->computes($args[0]->value)) {
            $last = array_pop($this->effects);
            if ($last?->kind !== 'write') {
                array_push($this->effects, ...array_filter([$last]));
                $last = null;
            }
            $this->add('compute', $e);
            array_push($this->effects, ...array_filter([$last]));
        }
        $type = $this->typeOf($e->var);
        if ($name === 'process' && $type !== null && preg_match('~^ApiPlatform\\\\State\\\\ProcessorInterface$~', $type) === 1) {
            // The processor of API Platform that saves.
            $this->add('write', $e, $label);
        } elseif ($type !== null && preg_match(self::OUTSIDE, $type) === 1) {
            $this->add('call', $e, $label);
        } elseif ($name === 'dispatch' && $args !== [] && ($type === null || preg_match('~MessageBus|Dispatcher~', $type) === 1) && !($type !== null && str_contains($type, 'EventDispatcher'))) {
            $this->add('send', $e, $label);
        } elseif (in_array($name, self::WRITES, true) && !$this->isCache($e->var)) {
            $this->add('write', $e, $label);
        } elseif (in_array($name, self::QUERY_WRITES, true) && $this->isQuery($e->var) && !($name === 'detach' && preg_match(self::QUERY_TYPE, (string) $type) === 1)) {
            foreach ($args as $arg) {
                if ($this->computes($arg->value)) {
                    $this->add('compute', $e);
                }
            }
            $this->add('write', $e, $label);
        } elseif ($this->isReadName($e instanceof Expr\MethodCall ? $e : new Expr\MethodCall($e->var, $e->name, $e->args))) {
            $this->add('read', $e, $label);
        } elseif (str_starts_with($name, 'set') && $args !== [] && $this->computes($args[0]->value)) {
            $this->add('compute', $e);
        }
    }

    /** @param array<Node\Arg> $args */
    private function findSql(array $args): ?string
    {
        $text = '';
        foreach (array_slice($args, 0, 1) as $arg) {
            $value = $arg->value instanceof Expr\Variable && is_string($arg->value->name) ? $this->texts[$arg->value->name] ?? $arg->value : $arg->value;
            foreach ((new NodeFinder())->find([$value], static fn (Node $node) => $node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart) as $part) {
                $text .= $part->value;
            }
        }
        return preg_match('/^\s*\(?\s*(SELECT|INSERT|UPDATE|DELETE|WITH|REPLACE|MERGE)\s|^\s*(BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK)\s*;?\s*$/i', $text) === 1 ? $text : null;
    }

    /** The record whose rows an expression gives: `Order::where(...)->get()`. */
    private function getRecordOf(Expr $e): ?string
    {
        for ($at = $e; $at instanceof Expr\MethodCall || $at instanceof Expr\NullsafeMethodCall;) {
            $at = $at->var;
        }
        if ($at instanceof Expr\StaticCall && $at->class instanceof Node\Name && $this->sources->isModel($at->class->toString())) {
            return $at->class->toString();
        }
        $type = $this->typeOf($at);
        return $type !== null && $this->sources->isRecord($type) ? $type : null;
    }

    /** The record behind `$order->customer`, when a relation of the model or the type of the property says it. */
    private function getRelated(Expr\PropertyFetch|Expr\NullsafePropertyFetch $e): ?string
    {
        $record = $e->name instanceof Node\Identifier ? $this->typeOf($e->var) : null;
        return $record !== null && $this->sources->isRecord($record) ? $this->sources->getRelated($record, $e->name->toString())[0] ?? null : null;
    }

    /** The class behind an expression, when the types say it. */
    private function typeOf(Expr $e): ?string
    {
        if ($e instanceof Expr\Variable && is_string($e->name)) {
            return $e->name === 'this' ? $this->class : ($this->types[$e->name] ?? null);
        }
        if (($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) && $e->name instanceof Node\Identifier && $e->var instanceof Expr\Variable && $e->var->name === 'this') {
            $name = $e->name->toString();
            // $this->Products of a controller of CakePHP is the table of that name.
            return $this->properties[$name] ?? (preg_match('/^[A-Z]/', $name) === 1 ? $this->sources->search("{$name}Table")[0] ?? null : null);
        }
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
            return $this->getRelated($e);
        }
        if ($e instanceof Expr\New_ && $e->class instanceof Node\Name) {
            return $e->class->toString();
        }
        return null;
    }

    /** @return array{string, string}|null the method of the project that is called */
    private function resolve(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall $e): ?array
    {
        if ($e instanceof Expr\FuncCall) {
            $name = $e->name instanceof Node\Name ? $e->name->toString() . '()' : $this->typeOf($e->name);
            // In a namespace the parser cannot tell whose function it is.
            $class = $name === null ? null : ($this->sources->find($name)['name'] ?? $this->sources->find((string) preg_replace('/^.*\\\\/', '', $name))['name'] ?? null);
            return $class !== null && $this->sources->findMethod($class, '__invoke') !== null ? [$class, '__invoke'] : null;
        }
        if (!$e->name instanceof Node\Identifier) {
            return null;
        }
        if ($e instanceof Expr\StaticCall) {
            $type = $e->class instanceof Node\Name ? $e->class->toString() : null;
            $type = in_array($type, ['self', 'static', 'parent'], true) ? $this->class : $type;
        } else {
            $type = $this->typeOf($e->var);
        }
        $class = $type === null ? null : ($type === $this->class ? $type : $this->sources->getImplementation($type));
        return $class !== null && $this->sources->findMethod($class, $e->name->toString()) !== null ? [$class, $e->name->toString()] : null;
    }

    private function isCache(Expr $e): bool
    {
        for (; $e instanceof Expr\MethodCall; $e = $e->var);
        $name = $e instanceof Expr\StaticCall && $e->class instanceof Node\Name ? $e->class->toString() : ($this->typeOf($e) ?? ($e instanceof Expr\PropertyFetch && $e->name instanceof Node\Identifier ? $e->name->toString() : ''));
        return preg_match('/(cache|redis)/i', $name) === 1;
    }

    /** Whether a query, a repository or a record is at the start of a chain of calls. */
    private function isQuery(Expr $e): bool
    {
        for ($at = $e, $calls = 0; true; $calls++) {
            if ($at instanceof Expr\MethodCall || $at instanceof Expr\NullsafeMethodCall) {
                if ($at->name instanceof Node\Identifier && in_array($at->name->toLowerString(), self::QUERIES, true) && !$this->isCollection($at->var)) {
                    return true;
                }
                $at = $at->var;
                continue;
            }
            if ($at instanceof Expr\StaticCall) {
                return $at->class instanceof Node\Name && ($this->sources->isModel($at->class->toString()) || preg_match('/(^|\\\\)DB$/', $at->class->toString()) === 1);
            }
            break;
        }
        $type = $this->typeOf($at);
        if ($type !== null) {
            return preg_match(self::QUERY_TYPE, $type) === 1 || $this->sources->isA($type, self::QUERY_TYPE) || $this->sources->isModel($type);
        }
        $name = $at instanceof Expr\Variable ? $at->name : ($at instanceof Expr\PropertyFetch && $at->name instanceof Node\Identifier ? $at->name->toString() : null);
        return is_string($name) && preg_match(self::QUERY_NAME, $name) === 1;
    }

    private function isCollection(Expr $e): bool
    {
        return $e instanceof Expr\FuncCall && $e->name instanceof Node\Name && $e->name->toString() === 'collect';
    }

    private static function show(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $e): string
    {
        $name = $e->name instanceof Node\Identifier ? $e->name->toString() : '?';
        if ($e instanceof Expr\StaticCall) {
            return ($e->class instanceof Node\Name ? $e->class->getLast() : '?') . "::{$name}()";
        }
        return "->{$name}()";
    }
}
