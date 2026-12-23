<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** Finds the methods of a project where the order of two processes may matter, from what their text shows. */
final class Hints
{
    public const string MONEY = '/(pay|paid|charge|refund|balance|wallet|credit|coupon|voucher|stock|inventory|quantity|seat|ticket|book|reserv|order|checkout|purchase|invoice|limit|quota|redeem|withdraw|transfer|points|saldo|estoque|cupom|pedido|pagamento|compra|venda|fatura|pontos)/i';

    /** How much a decision depends on what others do at the same time, by what it asks. The empty one is a value that is computed. */
    private const array STRENGTH = ['presence' => 0, 'state' => 2, 'number' => 4, '' => 4];

    public function __construct(private readonly Sources $sources, private readonly EffectReader $reader)
    {
    }

    /** @return list<Hint> the most promising first */
    public function find(): array
    {
        $found = [];
        foreach ($this->sources->classes as $class) {
            if (!$class['node'] instanceof Stmt\Class_ || $class['node']->isAbstract() || $this->sources->isRecord($class['name']) || preg_match('~(Fixture|Fixtures|Seeder|Factory|Test|Migration)$~', $class['name']) === 1) {
                continue;
            }
            foreach ($class['node']->getMethods() as $method) {
                $name = $method->name->toString();
                if ($method->isPublic() && !$method->isStatic() && ($method->stmts ?? []) !== [] && !Sources::isListener($method) && (!$method->isMagic() || $name === '__invoke')) {
                    foreach ($this->look($class['name'], $name) as $kind => [$weight, $text, $option, $line]) {
                        $found["{$class['name']}::{$name}"][$kind] = [$weight, $text, $option, $line];
                    }
                }
            }
        }
        $hints = [];
        foreach ($found as $method => $reasons) {
            [$class, $name] = explode('::', $method);
            // The method that is called has the same problem, and is the simpler place to look at.
            $own = array_diff_key($reasons, $this->getKindsBelow($class, $name, $found));
            if ($own !== []) {
                $node = $this->sources->findMethod($class, $name)[0];
                $weight = array_sum(array_column($own, 0)) + (preg_match(self::MONEY, substr($class, (int) strrpos($class, '\\')) . $name) === 1 ? 4 : 0);
                $hints[] = new Hint($class, $name, $this->sources->find($class)['file'], $node->getStartLine(), $weight, array_values(array_map(static fn (array $one) => ['text' => $one[1], 'option' => $one[2], 'line' => $one[3]], $own)));
            }
        }
        usort($hints, static fn (Hint $a, Hint $b) => [$b->weight, $a->class, $a->line] <=> [$a->weight, $b->class, $b->line]);
        return $hints;
    }

    /** @param array<string, array<string, mixed>> $found @return array<string, true> */
    private function getKindsBelow(string $class, string $method, array $found): array
    {
        $kinds = [];
        foreach ($this->reader->getCalls($class, $method) as $called) {
            if ($called !== "{$class}::{$method}") {
                $kinds += array_fill_keys(array_keys($found[$called] ?? []), true);
            }
        }
        return $kinds;
    }

    /** @return array<string, array{int, string, ?string, int}> by kind: weight, words, option of `tla php`, line */
    public function look(string $class, string $method): array
    {
        $effects = $this->reader->read($class, $method);
        $hints = [];
        $file = $this->sources->find($class)['file'] ?? '';
        $at = static fn (Effect $one): string => $one->file === $file ? "line {$one->line}" : basename($one->file) . ":{$one->line}";
        [$read, $lock, $loose, $isChecked, $isInside, $call, $early] = [null, null, null, false, false, null, null];
        foreach (Effect::flatten($effects) as $effect) {
            switch ($effect->kind) {
                case 'lock':
                    $lock = $effect;
                    $read = null;
                    $early = $isInside && $effect->text === 'outside' ? $effect : $early;
                    break;
                case 'claim':
                    // The UPDATE looks again itself. That says nothing of a sum that was made before, unless it asks for the version.
                    $isChecked = $isChecked || $loose?->kind !== 'compute' || $effect->text === 'version';
                    break;
                case 'read':
                    $read = $effect;
                    break;
                case 'decide':
                case 'compute':
                    if ($lock !== null && $read !== null) {
                        // It looks again under the lock. Whether there is a row at all, or a sum, is no second look at the state or number that it decided by.
                        $isChecked = $isChecked || $loose === null || $loose->kind === 'compute' || $loose->text === 'presence' || ($effect->kind === 'decide' && $effect->text !== 'presence');
                    } elseif ($loose === null || self::STRENGTH[$effect->text] > self::STRENGTH[$loose->text]) {
                        $loose = $effect;
                    }
                    break;
                case 'begin':
                    $isInside = true;
                    break;
                case 'commit':
                    $isInside = false;
                    $early = null;
                    break;
                case 'send':
                    if ($isInside) {
                        $hints['send'] ??= [3, "{$effect->text} is inside a transaction: a worker may take the job before the commit, or the rollback leaves it sent", null, $effect->line];
                    }
                    break;
                case 'call':
                    $call ??= $effect;
                    break;
                case 'write':
                    if ($early !== null) {
                        $hints['early'] ??= [5, "takes a lock ({$at($early)}) inside the transaction, so it is free again before the commit: the next one does not see what this one wrote ({$effect->text}, {$at($effect)})", null, $early->line];
                    }
                    if ($loose !== null && !$isChecked) {
                        $what = $loose->kind === 'compute' ? 'computes a value from what it read' : 'decides by what it read';
                        $strength = self::STRENGTH[$loose->text];
                        $hints['order'] = $lock === null
                            ? [1 + $strength, "{$what} ({$at($loose)}) and then writes ({$effect->text}, {$at($effect)}) without a lock: two at the same time may both pass", null, $loose->line]
                            : [3 + $strength, "{$what} ({$at($loose)}) before it takes the lock ({$at($lock)}): it may be old by then", null, $loose->line];
                    }
                    if ($call !== null) {
                        $hints['call'] ??= [2, "{$call->text} calls another system ({$at($call)}) before the write on {$at($effect)}: a crash in between leaves it done there and unknown here", '--crashes 1', $call->line];
                    }
                    break;
            }
        }
        // A property with #[ORM\Version] makes the second of two writes fail.
        if (isset($hints['order']) && array_filter($this->reader->getRecords($class, $method), $this->isVersioned(...)) !== []) {
            unset($hints['order']);
        }
        if ($lock !== null && !isset($hints['order']) && ($old = $this->findOld($class, $method)) !== null) {
            $hints['old'] = [3, "locks, and still uses the \${$old[0]} that it was given ({$old[1]}, line {$old[2]}): who called read it before the lock, so it may be old; read it again under the lock", null, $old[2]];
        }
        $writes = Effect::countWrites($effects);
        if (count($writes) > 1) {
            $places = array_values(array_unique(array_map($at, $writes)));
            $hints['crash'] = [2, 'writes ' . count($writes) . ' times outside of one transaction (' . implode(', ', array_slice($places, 0, 5)) . '): a crash in between leaves half of it', '--crashes 1', $writes[0]->line];
        }
        if ($writes !== [] && $this->isWorker($class, $method)) {
            $hints['twice'] = [1, 'is a job that writes: a queue may deliver it twice', '--redeliveries 1', $writes[0]->line];
        }
        return $hints;
    }

    /** @return array{string, string, int}|null a record that is a parameter, what is used of it, and where, if the method never reads it again */
    private function findOld(string $class, string $method): ?array
    {
        $node = $this->sources->findMethod($class, $method)[0];
        $finder = new NodeFinder();
        foreach ($node->params as $param) {
            $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : null;
            if ($name === null || !$param->type instanceof Node\Name || !$this->sources->isRecord($param->type->toString())) {
                continue;
            }
            $isIt = static fn (?Node $one): bool => $one instanceof Expr\Variable && $one->name === $name;
            $isKey = static fn (Node $one): bool => ($one instanceof Expr\PropertyFetch && $isIt($one->var) && $one->name instanceof Node\Identifier && $one->name->name === 'id')
                || ($one instanceof Expr\MethodCall && $isIt($one->var) && $one->name instanceof Node\Identifier && in_array($one->name->name, ['getKey', 'getId'], true));
            $isReadAgain = $finder->findFirst($node->stmts ?? [], static fn (Node $one): bool => $one instanceof Expr\MethodCall && $one->name instanceof Node\Identifier
                && (($isIt($one->var) && in_array($one->name->name, ['refresh', 'fresh', 'lockForUpdate', 'newQuery'], true))
                    || (preg_match('/^(find|where|lock|refresh|get|one|first)/i', $one->name->name) === 1 && array_filter($one->args, static fn (Node $arg) => $arg instanceof Node\Arg && ($isKey($arg->value) || $isIt($arg->value))) !== []))) !== null;
            $isReadAgain = $isReadAgain || $finder->findFirst($node->stmts ?? [], static fn (Node $one): bool => $one instanceof Expr\StaticCall && array_filter($one->args, static fn (Node $arg) => $arg instanceof Node\Arg && $isKey($arg->value)) !== []) !== null;
            $used = $finder->findFirst($node->stmts ?? [], static fn (Node $one): bool => $one instanceof Expr\PropertyFetch && $isIt($one->var) && $one->name instanceof Node\Identifier && $one->name->name !== 'id');
            if (!$isReadAgain && $used !== null) {
                return [$name, "\${$name}->{$used->name->name}", $used->getStartLine()];
            }
        }
        return null;
    }

    private function isVersioned(string $record): bool
    {
        foreach ($this->sources->find($record)['node']->getProperties() as $property) {
            if (Sources::hasAttribute($property, '~\\\\Version$~')) {
                return true;
            }
        }
        return false;
    }

    public function isWorker(string $class, string $method): bool
    {
        $node = $this->sources->find($class)['node'] ?? null;
        $found = $node?->getMethod($method);
        return $node !== null && $found !== null && (($method === 'handle' && $this->sources->isA($class, '~ShouldQueue$~'))
            || Sources::hasAttribute($found, '~\\\\AsMessageHandler$~')
            || ($method === '__invoke' && (Sources::hasAttribute($node, '~\\\\AsMessageHandler$~') || $this->sources->isA($class, '~MessageHandlerInterface$~'))));
    }
}
