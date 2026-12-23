<?php

namespace Flow;

class NotEnough extends \DomainException { public function __construct(public readonly int $missing, ?\Throwable $previous = null) { parent::__construct("missing $missing", 7, $previous); } }
function show(mixed ...$x): void { echo json_encode($x, JSON_UNESCAPED_SLASHES), "\n"; }
function t(int $n): string
{
    $log = '';
    try {
        $log .= 'a';
        if ($n === 1) { throw new NotEnough(3); }
        if ($n === 2) { throw new \LogicException('bad'); }
        if ($n === 3) { return $log . 'r'; }
        $log .= 'b';
    } catch (NotEnough | \InvalidArgumentException $e) {
        $log .= 'c' . $e->missing . $e->getCode();
    } catch (\Exception $e) {
        $log .= 'd' . $e->getMessage();
        try { throw new \RuntimeException('x', 1, $e); } catch (\RuntimeException $f) { $log .= $f->getPrevious()->getMessage(); } finally { $log .= 'F'; }
    } finally {
        $log .= 'f';
        echo $log, ' ';
    }
    return $log;
}
function fin(): int { try { return 1; } finally { return 2; } }
function fin2(): int { foreach ([1, 2, 3] as $i) { try { if ($i < 3) { continue; } return $i; } finally { echo "f$i "; } } return 0; }
function gen(int $n): \Generator { try { for ($i = 0; $i < $n; $i++) { $got = yield $i => $i * $i; if ($got) { echo "got $got "; } } } finally { echo 'end '; } return 'done'; }
function outer(): iterable { yield 0; $r = yield from gen(2); yield $r; yield from ['k' => 'v']; }
function counter(): int { static $n = 0; return ++$n; }
function addOne(array &$list, int &...$more): void { $list[] = 1; foreach ($more as &$m) { $m++; } }
function defaults(int $a, int|string $b = 5, ?array $c = null, float $d = 2): array { return [$a, $b, $c, $d, func_get_args()]; }
function &refTo(array &$a) { return $a; }

function main(): void
{
    foreach ([0, 1, 2, 3] as $n) { show(t($n)); }
    show(fin(), fin2());
    foreach (outer() as $k => $v) { show($k, $v); }
    $g = gen(3); show($g->current(), $g->send('hi'), $g->key(), $g->valid()); $g->next(); $g->next(); show($g->valid(), $g->getReturn());
    show(counter(), counter(), counter());
    $a = [5]; $p = 1; $q = 2; addOne($a, $p, $q); show($a, $p, $q);
    $b = $a; $b[] = 9; show($a, $b); $r = &$a[0]; $r = 'ref'; $copy = $a; $r = 'again'; show($a, $copy);
    unset($r); $m = ['x' => ['y' => 1]]; foreach ($m as $k => &$item) { $item['z'] = $k; } unset($item); show($m);
    show(defaults(1), defaults('2', d: 3), defaults(1, 'x', [1]));
    for ($i = 0, $s = ''; $i < 10; $i++) { if ($i % 2) continue; if ($i > 6) break; $s .= $i; } show($s, $i);
    $i = 5; while (true) { switch ($i--) { case 3: break 2; case 5: echo 'five '; case 4: echo 'four '; break; default: echo 'x'; } } show($i);
    $z = 0; do { $z += 2; } while ($z < 5); show($z);
    $fns = []; foreach ([1, 2] as $x) { $fns[] = fn ($y) => $x + $y; } show($fns[0](10), $fns[1](10));
    $total = 0; $add = function (int $n) use (&$total) { $total += $n; return $total; }; $add(3); $add(4); show($total);
    $compose = fn (callable ...$f) => fn ($x) => array_reduce($f, fn ($acc, $g) => $g($acc), $x); show($compose('trim', strrev(...), fn ($s) => $s . '!')('  abc '));
    $i = 1; $arr = []; $arr[$i] = ++$i; $arr[$i++] = $i++; show($arr, $i); $i = 1; show($i + $i++, $i + ++$i, $i . $i++);
    show(1 <=> 2, '10' == '1e1', 0 == 'a', null ?? 'd', '5' + '5.5', 7 / 2, 6 / 2, 2 ** 3, 2 ** -1, -7 % 3, 7.0, '1' . 1, 1 . '', true . '', 0.1 + 0.2);
    $u = 'x'; $u .= 'y'; $u[0] = 'z'; show($u, $u[1], $u[-1], "{$u}s ${u} {$m['x']['y']}");
}
