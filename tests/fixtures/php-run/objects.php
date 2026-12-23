<?php

declare(strict_types=1);

namespace Shop;

interface HasPrice { const CURRENCY = 'BRL'; public function price(): int; }
trait Counts {
    private int $count = 0;
    private static int $total = 0;
    public function hit(): static { $this->count++; self::$total++; return $this; }
    public function hits(): int { return $this->count; }
    public static function total(): int { return self::$total; }
    abstract public function name(): string;
}
trait Greets { public function hello(): string { return 'hello ' . $this->name(); } protected function who(): string { return 'greets'; } }
trait Shouts { public function hello(): string { return strtoupper($this->name()); } }
abstract class Item implements HasPrice, \Stringable, \JsonSerializable
{
    use Counts, Greets, Shouts { Greets::hello insteadof Shouts; Shouts::hello as shout; who as public whoIs; }
    public function __construct(protected readonly string $name, private int $cents = 100, public ?Item $parent = null) {}
    public function name(): string { return static::class . ':' . $this->name; }
    public function price(): int { return $this->cents; }
    public function __toString(): string { return "{$this->name}({$this->cents})"; }
    abstract protected function secret(): string;
    public function reveal(Item $other): string { return $other->secret() . '/' . $this->secret(); }
    public function jsonSerialize(): array { return ['n' => $this->name, 'c' => $this->cents]; }
    public function withPrice(int $cents): static { $copy = clone $this; $copy->cents = $cents; return $copy; }
    public static function make(string ...$names): array { return array_map(fn (string $n) => new static($n), $names); }
}
class Book extends Item
{
    public function secret(): string { return 'book-' . $this->name; }
    public function price(): int { return parent::price() * 2; }
}
final class Toy extends Item
{
    protected function secret(): string { return 'toy'; }
    public function __clone() { $this->parent = null; }
}
enum Suit: string implements HasPrice
{
    case Hearts = 'H'; case Spades = 'S';
    const Wild = self::Spades;
    public function price(): int { return match ($this) { self::Hearts => 1, self::Spades => 2 }; }
    public static function parse(string $s): self { return self::from($s); }
    public function label(): string { return ucfirst(strtolower($this->name)); }
}
enum Status { case On; case Off; }
class Magic implements \ArrayAccess, \IteratorAggregate, \Countable
{
    private array $data = [];
    public function __get(string $n): mixed { return $this->data[$n] ?? "no $n"; }
    public function __set(string $n, mixed $v): void { $this->data[$n] = $v; }
    public function __isset(string $n): bool { return isset($this->data[$n]); }
    public function __unset(string $n): void { unset($this->data[$n]); }
    public function __call(string $n, array $a): string { return $n . '(' . implode(',', $a) . ')'; }
    public static function __callStatic(string $n, array $a): string { return 'static ' . $n . count($a); }
    public function offsetExists(mixed $o): bool { return isset($this->data[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->data[$o]; }
    public function offsetSet(mixed $o, mixed $v): void { if ($o === null) { $this->data[] = $v; } else { $this->data[$o] = $v; } }
    public function offsetUnset(mixed $o): void { unset($this->data[$o]); }
    public function getIterator(): \Iterator { yield from $this->data; }
    public function count(): int { return count($this->data); }
    public function __invoke(int $x): int { return $x * 2; }
}
class Node2 { public $next = null; public array $kids = []; public function __construct(public int $v) {} }

function show(mixed $x): void { echo json_encode($x), "\n"; }
function attempt(callable $f): void { try { show($f()); } catch (\Throwable $e) { echo $e::class, ': ', preg_replace('/, called in.*| in \/.*/', '', $e->getMessage()), ' @', $e->getLine(), "\n"; } }

function main(): void
{
    $b = new Book('php', 500);
    $t = new Toy(name: 'car', parent: $b);
    echo $b, ' ', $t, "\n";
    show([$b->price(), $t->price(), $b->name(), $b->hello(), $b->shout(), $t->whoIs(), Book::CURRENCY, $b->reveal($t)]);
    $b->hit()->hit(); $t->hit();
    show([$b->hits(), $t->hits(), Item::total(), Book::total(), Toy::total()]);
    $c = $t->withPrice(7);
    show([$c, $t, $c->parent, $t->parent === $b, $c == $t, $b == new Book('php', 500), $b instanceof Item, $b instanceof HasPrice, $b instanceof Toy]);
    show(Book::make('a', 'b'));
    show([Suit::from('H')->label(), Suit::tryFrom('X'), Suit::Wild->price(), Suit::cases(), Suit::parse('S')->name, Suit::Hearts === Suit::from('H'), Status::On === Status::Off, Status::On instanceof \UnitEnum, Suit::Hearts instanceof \BackedEnum]);
    attempt(fn () => Suit::from('Z'));
    attempt(fn () => $b->name);
    attempt(function () use ($t) { $t->parent = 5; });
    attempt(fn () => new Toy(5));
    attempt(fn () => new Item('x'));
    attempt(fn () => (new Toy('x'))->nope());
    attempt(fn () => (new Toy('x'))->secret());
    attempt(fn () => new Toy());
    attempt(fn () => null->foo());
    attempt(fn () => match (3) { 1, 2 => 'a' });
    attempt(fn () => match ('x"y') { 1, 2 => 'a' });
    attempt(fn () => 1 % 0);
    attempt(fn () => intdiv(PHP_INT_MIN, -1));
    attempt(fn () => 'abc' * 2);
    attempt(fn () => [] + 1);
    attempt(fn () => strlen(5));
    $m = new Magic();
    $m->a = 1; $m['b'] = 2; $m[] = 3; unset($m->a);
    show([$m->a, $m->b, isset($m->a), isset($m['b']), $m->zap(1, 2), Magic::boo(1), count($m), $m(4), iterator_to_array($m), $m['zz'] ?? 'none', $m->qq ?? 'nil', empty($m['b'])]);
    foreach ($m as $k => $v) { echo $k, '=', $v, ';'; }
    echo "\n";
    $n = new Node2(1); $n->next = new Node2(2); $n->next->next = new Node2(3);
    $n->kids['x']['y'][] = 5; $n->next->kids[] = $n;
    $same = $n->next; $same->v = 42;
    show([$n->next->v, $n->kids, $n?->next?->next?->next?->v, $n->next->next->next?->foo->bar(), $n->next->kids[0]->v]);
    $anon = new class(5) extends Node2 { public function twice(): int { return $this->v * 2; } };
    show([$anon->twice(), $anon instanceof Node2]);
    $f = $b->withPrice(...); show($f(3)); $g = strtoupper(...); show($g('abc')); show(array_map(Suit::from(...), ['H', 'S']));
    $bound = \Closure::bind(function () { return $this->cents; }, $b, Item::class); show($bound());
    show((function () { return $this->v; })->call($n));
    [$x, [, $y]] = [1, [2, 3]]; show([$x, $y]);
    ['a' => $aa, 'b' => ['c' => $cc]] = ['a' => 1, 'b' => ['c' => 2]]; show([$aa, $cc]);
    [$x, $y] = [$y, $x]; show([$x, $y]);
    $o = new \stdClass(); $o->foo = 1; $o->{'bar baz'} = [1]; $o->{'bar baz'}[] = 2; show($o); show((array) $o); foreach ($o as $k => $v) { echo $k; } echo "\n";
    show(clone $o == $o); show((object) ['a' => 1]);
}
