<?php

declare(strict_types=1);

final readonly class Money { public function __construct(public int $amount, public string $currency = 'BRL') { if ($amount < 0) { throw new InvalidArgumentException("negative: {$amount}"); } } public function plus(self $o): self { return new self($this->amount + $o->amount, $this->currency); } public function equals(self $o): bool { return $this == $o; } }
abstract class Collection2 implements IteratorAggregate, Countable { protected array $items = []; public static function of(mixed ...$items): static { $c = new static(); $c->items = $items; return $c; } public function getIterator(): Iterator { return new ArrayIterator($this->items); } public function count(): int { return count($this->items); } public function map(callable $f): array { return array_map($f, $this->items); } }
final class Moneys extends Collection2 { public function sum(): Money { return array_reduce($this->items, fn (Money $c, Money $m) => $c->plus($m), new Money(0)); } }
function show(mixed ...$x): void { echo json_encode($x), "\n"; }
class Weird { public function __toString(): string { return 'weird'; } }

function main(): void
{
    $m = Moneys::of(new Money(1), new Money(5), new Money(3)); show($m->sum(), count($m), $m->map(fn ($x) => $x->amount), (new Money(2))->equals(new Money(2)), new Money(2) == new Money(3));
    try { $x = new Money(1); $x->amount = 2; } catch (Error $e) { show($e->getMessage()); }
    try { new Money(-1); } catch (InvalidArgumentException $e) { show($e->getMessage(), $e->getLine()); }
    $list = [new Money(3), new Money(1), new Money(2)]; usort($list, fn (Money $a, Money $b) => $a->amount <=> $b->amount); show($list, array_column($list, 'amount'), array_column($list, null, 'amount'));
    $a = ['b' => 2, 'a' => 1, 'c' => 3]; ksort($a); show($a); arsort($a); show($a); asort($a); show(array_keys($a)); uasort($a, fn ($x, $y) => $y - $x); show($a); uksort($a, strcmp(...)); show($a);
    show(array_filter([1, 0, 2, null]), array_filter(['a' => 1, 'b' => 2], fn ($k) => $k === 'b', ARRAY_FILTER_USE_KEY), array_map(null, [1, 2], ['a', 'b']), array_map(fn ($a, $b) => $a . $b, ['x', 'y'], ['1', '2']), array_map(fn ($v) => $v * 2, ['q' => 4]));
    show(array_merge([1], [2]), [...[1, 2], ...['a' => 1]], array_slice([1, 2, 3], 1), array_splice($list, 0, 1), array_unique([1, '1', 2]), array_diff([1, 2, 3], [2]), array_intersect_key(['a' => 1, 'b' => 2], ['a' => 0]), array_flip(['a', 'b']), array_fill_keys(['a'], 0), range(1, 3), array_search('2', ['1', '2'], true), in_array(new Money(1), [new Money(1)]), in_array(new Money(1), [new Money(1)], true));
    $q = [3, 1, 2]; array_push($q, 5); show(array_pop($q), array_shift($q), $q); array_unshift($q, 'n'); show($q, end($q), reset($q), key($q), next($q), max(1, 5, 3), min([4, 2]), array_sum([1, 2.5]), array_product([2, 3]));
    array_walk($q, function (&$v, $k, $p) { $v = "$p$k$v"; }, 'p'); show($q);
    show(sprintf('%05.2f|%s|%d|%\'*10s|%x', 3.14159, 'a', 42, 'right', 255), implode(',', [1, null, 2.5, true, new Weird()]), explode(',', 'a,b,c', 2), str_pad('5', 3, '0', STR_PAD_LEFT), number_format(1234567.891, 2), number_format(1234567.891, 2, ',', '.'), ucwords('hello world'), trim('--x--', '-'), substr('hello', -3, 2), str_replace(['a', 'b'], ['1', '2'], 'aabbc', $n), $n, wordwrap('The quick brown fox', 10, "\n", true));
    show(preg_match('/(\d+)-(?<w>\w+)/', 'ab 12-xy', $mm), $mm, preg_replace('/\d/', '#', 'a1b2'), preg_replace_callback('/\d/', fn ($m) => (string) ($m[0] * 2), 'a1b2'), preg_split('/[\s,]+/', 'a, b  c'));
    show(json_decode('{"a":{"b":[1,2]}}', true), intdiv(7, 2), (int) '12abc', (float) '1.5', (bool) '0', (string) 1.0, 10 / 4, round(2.5), floor(-1.5), PHP_INT_MAX + 1, is_numeric('1e5'), abs(-5), PHP_EOL);
    $d = new DateTimeImmutable('2026-01-31 10:00:00'); $e = $d->modify('+1 month'); show($d->format('Y-m-d H:i'), $e->format('Y-m-d'), $e > $d, $d == new DateTimeImmutable('2026-01-31T10:00:00Z'), $d->diff($e)->days, $d->add(new DateInterval('P1DT2H'))->format(DATE_ATOM), $d->getTimestamp(), $d->diff($e)->format('%m %d %R%a'), $e->setTime(1, 2)->format('c'));
    $dt = new DateTime('2026-01-01'); $dt2 = $dt->modify('+1 day'); show($dt === $dt2, $dt->format('D, d M'), DateTimeImmutable::createFromFormat('Y-m-d H:i', '2026-05-05 12:30')->format('U'), max($d->getTimestamp(), 5));
    $s = new SplObjectStorage(); $k = new Weird(); $s->attach($k); $s[$k] = 'data'; show(count($s), $s[$k], $s->contains(new Weird())); $qq = new SplQueue(); $qq->enqueue(1); $qq->enqueue(2); show($qq->dequeue(), count($qq), $qq->isEmpty());
    show(is_callable('strlen'), is_callable([$m, 'sum']), call_user_func([$m, 'count']), call_user_func_array('max', [1, 2]), method_exists($m, 'nope'), $m::class, get_class($k), is_a($m, 'Collection2'), get_object_vars(new Money(4)), $k instanceof Stringable, array_is_list([1, 2]), array_key_last([1, 2, 3]), compact('n'), str_contains('abc', 'b'), PHP_VERSION_ID > 80000);
    $arr = ['x' => ['y' => ['z' => 1]]]; $arr['x']['y']['w'] ??= 5; $arr['x']['y']['z'] ??= 9; $arr['n'] ??= []; $arr['n'][] = 1; unset($arr['x']['y']['z']); show($arr, isset($arr['x']['q']['r']), $arr['x']['q']['r'] ?? 'def', empty($arr['n']));
    echo strrev(strval(123)), md5('a'), bin2hex('ab'), dechex(255), "\n"; printf("%s-%s\n", 'a', 'b'); print('p' . "\n");
}
