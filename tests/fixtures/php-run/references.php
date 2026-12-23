<?php

declare(strict_types=1);

namespace References;

final class Node
{
    public ?Node $next = null;
    public function __construct(public int $value) {}
}

final class Unset_ { public int $n; }

final class Holder
{
    public array $items = [3, 1];
    private array $nested = [[]];
    private int $count = 1;
    private ?Node $node = null;
    public $any = null;
    public ?string $late;

    public function push(array $more): void
    {
        array_push($this->items, ...$more);
        array_push($this->nested[0], ...$more, ...[9]);
        array_unshift($this->items, 0, ...$more);
        array_splice($this->items, ...[1, 1]);
    }

    public function sortNamed(): void { sort(array: $this->items); usort(callback: fn (int $a, int $b): int => $b <=> $a, array: $this->nested[0]); }
    public function up(): void { increment($this->count); }
    public function put(): void { replace($this->node, new Node(5)); replace($this->any, new Node(6)); replace($this->any, 'x'); }
    public function putNamed(): void { replace(by: new Node(8), what: $this->node); }
    public function readLate(): void { replace($this->late, null); }

    /** Adds at the end of the list through a reference that walks along it. */
    public function append(int $value): void
    {
        $at = &$this->node;
        while ($at !== null) {
            $at = &$at->next;
        }
        $at = new Node($value);
    }

    public function show(): string { return json_encode([$this->items, $this->nested, $this->count, $this->node, $this->any]); }
}

function increment(int &$n): void { $n++; }
function replace(mixed &$what, mixed $by): void { $what = $by; }
function addAll(array &$to, int ...$values): void { foreach ($values as $value) { $to[] = $value; } }
function clear(mixed &...$all): void { foreach ($all as $key => $_) { $all[$key] = null; } }
function keep(mixed ...$all): void { $all[0] = 'changed'; }
function names(int $first, int ...$others): string { return json_encode([$first, $others]); }

function attempt(\Closure $call): void
{
    try {
        $call();
        echo "fine\n";
    } catch (\Throwable $error) {
        echo $error::class, ': ', $error->getMessage(), "\n";
    }
}

function main(): void
{
    $holder = new Holder();
    $holder->push([7, 8]);
    echo $holder->show(), "\n";
    $holder->sortNamed();
    $holder->up();
    $holder->put();
    echo $holder->show(), "\n";
    $holder->putNamed();
    $holder->append(1);
    $holder->append(2);
    echo $holder->show(), "\n";
    $holder->readLate();
    echo json_encode($holder->late), "\n";

    $list = [1];
    addAll($list, ...[2, 3]);
    $all = [$list, 4, 5];
    addAll(...$all);
    array_push(...$all);
    $named = ['what' => 1, 'by' => 2];
    replace(...$named);
    echo json_encode([$list, $all, $named]), "\n";
    addAll(...[[1], 2]);
    keep(...$holder->items);
    $a = 1;
    $b = 2;
    clear($a, $b);
    echo json_encode([$a, $b, $holder->items]), "\n";
    $a = 1;
    call_user_func_array(replace(...), [&$a, 5]);
    $shared = [&$a];
    keep(...$shared);
    call_user_func_array(keep(...), $shared);
    echo $a, names(first: 1, others: 2), names(1, ...['a' => 2]), "\n";

    $data = [3, 1, 2];
    $other = ['c', 'a', 'b'];
    array_multisort($data, SORT_DESC, $other);
    echo json_encode([$data, $other]), "\n";
    $columns = [[3, 1], ['x', 'y']];
    array_multisort(...$columns);
    array_multisort($columns[1], SORT_ASC, [5, 4]);
    echo json_encode($columns), "\n";

    preg_match('/b(.)/', 'abc', matches: $found);
    $text = str_replace('a', 'b', 'banana', count: $count);
    preg_replace_callback(subject: 'aXb', callback: fn (array $m): string => '-', pattern: '/X/', count: $times);
    echo json_encode([$found, $text, $count, $times]), "\n";
    sscanf('12 apples', '%d %s', $number, $what);
    echo $number, $what, "\n";
    array_walk(callback: function (int &$n, int $key, int $by): void { $n += $by; }, array: $data, arg: 10);
    echo json_encode($data), "\n";
    $add = array_push(...);
    $more = [1, 2];
    $add($data, ...$more);
    $sort = 'rsort';
    $sort($data);
    echo json_encode($data), "\n";

    attempt(fn () => increment(1 + 1));
    attempt(fn () => array_pop([1]));
    attempt(fn () => replace(by: 1, what: [2]));
    attempt(function () { $value = 1; replace($value ?? 2, 3); });
    attempt(function () { $holder = new Unset_(); increment($holder->n); });
    attempt(function () { $undefined = []; replace($undefined['a']['b'], 3); echo json_encode($undefined), "\n"; });
}
