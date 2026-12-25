<?php

declare(strict_types=1);

// The iterators and the less common structures of PHP's SPL, as the interpreter
// of `tla php` runs them. This file is read, never executed.

namespace {

abstract class SplHeap implements Iterator, Countable
{
    private array $heap = [];
    private bool $isCorrupted = false;
    private bool $isLocked = false;

    abstract protected function compare(mixed $value1, mixed $value2): int;
    public function dump_(): array { return ["\0SplHeap\0flags" => 0, "\0SplHeap\0isCorrupted" => $this->isCorrupted, "\0SplHeap\0heap" => $this->heap]; }
    public function __serialize(): array
    {
        $this->check_();
        if (PHP_VERSION_ID < 80500) {
            return \TlaPhp\Php\own_properties($this, self::class); // What is in it is lost there.
        }
        return [\TlaPhp\Php\own_properties($this, self::class), ['flags' => 0, 'heap_elements' => $this->heap]];
    }
    public function __unserialize(array $data): void
    {
        if (PHP_VERSION_ID < 80500) {
            \TlaPhp\Php\restore_properties($this, $data);
            return;
        }
        $this->check_();
        if (count($data) !== 2 || !is_array($data[0] ?? null) || !is_int($data[1]['flags'] ?? null) || !is_array($data[1]['heap_elements'] ?? null)) {
            throw new Exception('Invalid serialization data for ' . static::class . ' object');
        }
        $this->heap = array_values($data[1]['heap_elements']);
        \TlaPhp\Php\restore_properties($this, $data[0]);
    }
    public function __debugInfo(): array { return $this->dump_(); }
    private function check_(bool $writes = true): void
    {
        if ($this->isCorrupted) {
            throw new RuntimeException('Heap is corrupted, heap properties are no longer ensured.');
        }
        if ($writes && $this->isLocked) {
            throw new RuntimeException('Heap cannot be changed when it is already being modified.');
        }
    }
    public function insert(mixed $value): true
    {
        $this->check_();
        $this->isLocked = true;
        $at = count($this->heap);
        try {
            while ($at > 0 && $this->compare($this->heap[intdiv($at - 1, 2)], $value) < 0) {
                $this->heap[$at] = $this->heap[intdiv($at - 1, 2)];
                $at = intdiv($at - 1, 2);
            }
        } catch (Throwable $error) {
            $this->isCorrupted = true;
            throw $error;
        } finally {
            $this->isLocked = false;
            $this->heap[$at] = $value;
        }
        return true;
    }
    private function remove_(): mixed
    {
        $top = $this->heap[0];
        $bottom = array_pop($this->heap);
        $count = count($this->heap);
        if ($count === 0) {
            return $top;
        }
        $this->isLocked = true;
        $at = 0;
        try {
            for ($limit = intdiv($count, 2); $at < $limit; $at = $child) {
                $child = 2 * $at + 1;
                $next = $child + 1 === $count ? $bottom : $this->heap[$child + 1] ?? null;
                if ($child !== $count && $this->compare($next, $this->heap[$child]) > 0) {
                    $child++;
                }
                if ($child === $count || $this->compare($bottom, $this->heap[$child]) >= 0) {
                    break;
                }
                $this->heap[$at] = $this->heap[$child];
            }
        } catch (Throwable $error) {
            $this->isCorrupted = true;
            throw $error;
        } finally {
            $this->isLocked = false;
            $this->heap[$at] = $bottom;
        }
        return $top;
    }
    public function extract(): mixed
    {
        $this->check_();
        return $this->heap === [] ? throw new RuntimeException("Can't extract from an empty heap") : $this->remove_();
    }
    public function top(): mixed
    {
        $this->check_(false);
        return $this->heap === [] ? throw new RuntimeException("Can't peek at an empty heap") : $this->heap[0];
    }
    public function count(): int { return count($this->heap); }
    public function isEmpty(): bool { return $this->heap === []; }
    public function rewind(): void {}
    public function current(): mixed { return $this->heap[0] ?? null; }
    public function key(): int { return count($this->heap) - 1; }
    public function next(): void
    {
        $this->check_();
        if ($this->heap !== []) {
            $this->remove_();
        }
    }
    public function valid(): bool { return $this->heap !== []; }
    public function recoverFromCorruption(): true { $this->isCorrupted = false; return true; }
    public function isCorrupted(): bool { return $this->isCorrupted; }
}
class SplMinHeap extends SplHeap
{
    protected function compare(mixed $value1, mixed $value2): int { return $value2 <=> $value1; }
}
class SplMaxHeap extends SplHeap
{
    protected function compare(mixed $value1, mixed $value2): int { return $value1 <=> $value2; }
}
class SplPriorityQueue implements Iterator, Countable
{
    const EXTR_BOTH = 3;
    const EXTR_PRIORITY = 2;
    const EXTR_DATA = 1;
    private array $heap = [];
    private int $flags = 1;
    private bool $isCorrupted = false;
    private bool $isLocked = false;

    public function compare(mixed $priority1, mixed $priority2): int { return $priority1 <=> $priority2; }
    public function dump_(): array { return ["\0SplPriorityQueue\0flags" => $this->flags, "\0SplPriorityQueue\0isCorrupted" => $this->isCorrupted, "\0SplPriorityQueue\0heap" => $this->heap]; }
    public function __serialize(): array
    {
        $this->check_();
        if (PHP_VERSION_ID < 80500) {
            return \TlaPhp\Php\own_properties($this, self::class); // What is in it is lost there.
        }
        return [\TlaPhp\Php\own_properties($this, self::class), ['flags' => $this->flags, 'heap_elements' => $this->heap]];
    }
    public function __unserialize(array $data): void
    {
        if (PHP_VERSION_ID < 80500) {
            \TlaPhp\Php\restore_properties($this, $data);
            return;
        }
        $this->check_();
        if (count($data) !== 2 || !is_array($data[0] ?? null) || !is_int($data[1]['flags'] ?? null) || ($data[1]['flags'] & 3) === 0 || !is_array($data[1]['heap_elements'] ?? null)) {
            throw new Exception('Invalid serialization data for ' . static::class . ' object');
        }
        foreach ($data[1]['heap_elements'] as $entry) {
            if (!is_array($entry) || count($entry) !== 2 || !array_key_exists('data', $entry) || !array_key_exists('priority', $entry)) {
                throw new Exception('Invalid serialization data for ' . static::class . ' object');
            }
        }
        $this->flags = $data[1]['flags'] & 3;
        $this->heap = array_values($data[1]['heap_elements']);
        \TlaPhp\Php\restore_properties($this, $data[0]);
    }
    public function __debugInfo(): array { return $this->dump_(); }
    private function check_(bool $writes = true): void
    {
        if ($this->isCorrupted) {
            throw new RuntimeException('Heap is corrupted, heap properties are no longer ensured.');
        }
        if ($writes && $this->isLocked) {
            throw new RuntimeException('Heap cannot be changed when it is already being modified.');
        }
    }
    private function show_(array $entry): mixed { return match ($this->flags) { 1 => $entry['data'], 2 => $entry['priority'], 3 => $entry }; }
    public function setExtractFlags(int $flags): int
    {
        if (($flags & 3) === 0) {
            throw new RuntimeException('Must specify at least one extract flag');
        }
        return $this->flags = $flags & 3;
    }
    public function getExtractFlags(): int { return $this->flags; }
    public function insert(mixed $value, mixed $priority): true
    {
        $this->check_();
        $this->isLocked = true;
        $at = count($this->heap);
        try {
            while ($at > 0 && $this->compare($this->heap[intdiv($at - 1, 2)]['priority'], $priority) < 0) {
                $this->heap[$at] = $this->heap[intdiv($at - 1, 2)];
                $at = intdiv($at - 1, 2);
            }
        } catch (Throwable $error) {
            $this->isCorrupted = true;
            throw $error;
        } finally {
            $this->isLocked = false;
            $this->heap[$at] = ['data' => $value, 'priority' => $priority];
        }
        return true;
    }
    private function remove_(): mixed
    {
        $top = $this->heap[0];
        $bottom = array_pop($this->heap);
        $count = count($this->heap);
        if ($count === 0) {
            return $this->show_($top);
        }
        $this->isLocked = true;
        $at = 0;
        try {
            for ($limit = intdiv($count, 2); $at < $limit; $at = $child) {
                $child = 2 * $at + 1;
                $next = $child + 1 === $count ? $bottom : $this->heap[$child + 1] ?? null;
                if ($child !== $count && $this->compare($next['priority'], $this->heap[$child]['priority']) > 0) {
                    $child++;
                }
                if ($child === $count || $this->compare($bottom['priority'], $this->heap[$child]['priority']) >= 0) {
                    break;
                }
                $this->heap[$at] = $this->heap[$child];
            }
        } catch (Throwable $error) {
            $this->isCorrupted = true;
            throw $error;
        } finally {
            $this->isLocked = false;
            $this->heap[$at] = $bottom;
        }
        return $this->show_($top);
    }
    public function extract(): mixed
    {
        $this->check_();
        return $this->heap === [] ? throw new RuntimeException("Can't extract from an empty heap") : $this->remove_();
    }
    public function top(): mixed
    {
        $this->check_(false);
        return $this->heap === [] ? throw new RuntimeException("Can't peek at an empty heap") : $this->show_($this->heap[0]);
    }
    public function count(): int { return count($this->heap); }
    public function isEmpty(): bool { return $this->heap === []; }
    public function rewind(): void {}
    public function current(): mixed { return $this->heap === [] ? null : $this->show_($this->heap[0]); }
    public function key(): int { return count($this->heap) - 1; }
    public function next(): void
    {
        $this->check_();
        if ($this->heap !== []) {
            $this->remove_();
        }
    }
    public function valid(): bool { return $this->heap !== []; }
    public function recoverFromCorruption(): true { $this->isCorrupted = false; return true; }
    public function isCorrupted(): bool { return $this->isCorrupted; }
}

class SplFixedArray implements IteratorAggregate, ArrayAccess, Countable, JsonSerializable
{
    private array $items = [];

    public function __construct(int $size = 0) { $this->items = $size < 0 ? throw new ValueError('SplFixedArray::__construct(): Argument #1 ($size) must be greater than or equal to 0') : ($size === 0 ? [] : array_fill(0, $size, null)); }
    public function __wakeup(): void {}
    public function dump_(): array { return $this->items; }
    public function __serialize(): array { return $this->items + \TlaPhp\Php\own_properties($this, self::class); }
    public function __unserialize(array $data): void
    {
        if ($this->items !== []) {
            return;
        }
        $this->items = array_values(array_filter($data, is_int(...), ARRAY_FILTER_USE_KEY));
        \TlaPhp\Php\restore_properties($this, array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY));
    }
    public function count(): int { return count($this->items); }
    public function toArray(): array { return $this->items; }
    public static function fromArray(array $array, bool $preserveKeys = true): SplFixedArray
    {
        $size = 0;
        foreach ($preserveKeys ? $array : [] as $key => $_) {
            $size = is_int($key) && $key >= 0 ? max($size, $key + 1) : throw new InvalidArgumentException('array must contain only positive integer keys');
        }
        is_int($size) || throw new InvalidArgumentException('integer overflow detected');
        $made = new SplFixedArray($preserveKeys ? $size : count($array));
        $at = 0;
        foreach ($array as $key => $value) {
            $made->items[$preserveKeys ? $key : $at++] = $value;
        }
        return $made;
    }
    public function getSize(): int { return count($this->items); }
    public function setSize(int $size): true
    {
        if ($size < 0) {
            throw new ValueError('SplFixedArray::setSize(): Argument #1 ($size) must be greater than or equal to 0');
        }
        $this->items = array_slice($this->items, 0, $size);
        while (count($this->items) < $size) {
            $this->items[] = null;
        }
        return true;
    }
    private function at_(mixed $index): int
    {
        return match (true) {
            is_int($index) => $index,
            is_bool($index) => (int) $index,
            is_float($index) => $index === floor($index) ? (int) $index : \TlaPhp\deprecated("Implicit conversion from float {$index} to int loses precision") ?? (int) $index,
            is_string($index) && (string) (int) $index === $index => (int) $index,
            is_resource($index) => \TlaPhp\warn('Resource ID#' . (int) $index . ' used as offset, casting to integer (' . (int) $index . ')') ?? (int) $index,
            default => throw new TypeError('Cannot access offset of type ' . get_debug_type($index) . ' on SplFixedArray'),
        };
    }
    private function find_(mixed $index): int
    {
        if ($index === null) {
            throw new Error('[] operator not supported for SplFixedArray');
        }
        $at = $this->at_($index);
        return $at >= 0 && $at < count($this->items) ? $at : throw (PHP_VERSION_ID < 80400 ? new RuntimeException('Index invalid or out of range') : new OutOfBoundsException('Index invalid or out of range'));
    }
    public function offsetExists($index): bool { return isset($this->items[$this->at_($index)]); }
    public function offsetGet($index): mixed { return $this->items[$this->find_($index ?? throw new TypeError('Cannot access offset of type null on SplFixedArray'))]; }
    public function offsetSet($index, mixed $value): void { $this->items[$this->find_($index)] = $value; }
    public function offsetUnset($index): void { $this->items[$this->find_($index ?? throw new TypeError('Cannot access offset of type null on SplFixedArray'))] = null; }
    public function all_(): array { return $this->items; }
    public function rawFlags_(): int { return 0; }
    public function isOverObject_(): bool { return false; }
    public function read_(int $key): mixed { return $this->items[$key]; }
    public function getIterator(): Iterator { $iterator = new ArrayIterator(); $iterator->adopt_($this); return $iterator; }
    public function jsonSerialize(): array { return $this->items; }
}

class EmptyIterator implements Iterator
{
    public function current(): never { throw new BadMethodCallException('Accessing the value of an EmptyIterator'); }
    public function next(): void {}
    public function key(): never { throw new BadMethodCallException('Accessing the key of an EmptyIterator'); }
    public function valid(): false { return false; }
    public function rewind(): void {}
}

class IteratorIterator implements OuterIterator
{
    private ?Iterator $inner = null;
    private bool $isAt = false;
    private mixed $value = null;
    private mixed $key = null;
    private int $position = 0;

    public function __construct(Traversable $iterator, ?string $class = null) { $this->start_($iterator); }
    public function dump_(): array { return []; }
    protected function start_(Traversable $iterator): void
    {
        $this->made_();
        while ($iterator instanceof IteratorAggregate) {
            $class = $iterator::class;
            $iterator = $iterator->getIterator();
            if (!$iterator instanceof Traversable) {
                throw new LogicException("{$class}::getIterator() must return an object that implements Traversable");
            }
        }
        $this->inner = $iterator;
    }
    private bool $isMade = false;
    /** Only one constructor may run, and it once. */
    protected function made_(): void
    {
        if ($this->isMade && \TlaPhp\is_command_line()) {
            for ($class = static::class; !\TlaPhp\is_stub($class); $class = get_parent_class($class));
            throw new BadMethodCallException("{$class}::getIterator() must be called exactly once per instance");
        }
        $this->isMade = true;
    }
    protected function check_(): void
    {
        if (!$this->isMade && \TlaPhp\is_command_line()) {
            throw new Error('The object is in an invalid state as the parent constructor was not called');
        }
    }
    protected function inner_(): Iterator { return $this->inner ?? throw new Error('The object is in an invalid state as the parent constructor was not called'); }
    protected function leave_(?Iterator $inner): void { $this->inner = $inner; }
    protected function forget_(): void { [$this->isAt, $this->value, $this->key] = [false, null, null]; }
    protected function isAt_(): bool { return $this->isAt; }
    protected function position_(?int $position = null): int { return $this->position = $position ?? $this->position; }
    protected function set_(mixed $value, mixed $key): void { [$this->isAt, $this->value, $this->key] = [true, $value, $key]; }
    protected function rewind_(): void
    {
        $this->forget_();
        $this->position = 0;
        $this->inner_()->rewind();
    }
    protected function fetch_(bool $checks = true): bool
    {
        $this->forget_();
        if ($checks && !$this->inner_()->valid()) {
            return false;
        }
        $value = $this->inner_()->current();
        $this->set_($value, $this->inner_()->key());
        return true;
    }
    protected function next_(bool $forgets = true): void
    {
        if ($forgets) {
            $this->forget_();
        }
        $this->inner_()->next();
        $this->position++;
    }

    public function getInnerIterator(): ?Iterator { $this->inner_(); return $this->inner; }
    public function rewind(): void { $this->rewind_(); $this->fetch_(); }
    public function valid(): bool { $this->inner_(); return $this->isAt; }
    public function key(): mixed { $this->inner_(); return $this->key; }
    public function current(): mixed { $this->inner_(); return $this->value; }
    public function next(): void { $this->next_(); $this->fetch_(); }
}

abstract class FilterIterator extends IteratorIterator
{
    abstract public function accept(): bool;
    public function __construct(Iterator $iterator) { $this->start_($iterator); }
    private function find_(): void
    {
        while ($this->fetch_()) {
            if ($this->accept()) {
                return;
            }
            $this->inner_()->next();
        }
        $this->forget_();
    }
    public function rewind(): void { $this->rewind_(); $this->find_(); }
    public function next(): void { $this->next_(); $this->find_(); }
}
class CallbackFilterIterator extends FilterIterator
{
    private $callback;
    public function __construct(Iterator $iterator, callable $callback) { $this->callback = $callback; $this->start_($iterator); }
    protected function callback_(): callable { return $this->callback; }
    public function accept(): bool { return (bool) call_user_func($this->callback, $this->current(), $this->key(), $this->getInnerIterator()); }
}
abstract class RecursiveFilterIterator extends FilterIterator implements RecursiveIterator
{
    public function __construct(RecursiveIterator $iterator) { $this->start_($iterator); }
    public function hasChildren(): bool { return $this->inner_()->hasChildren(); }
    public function getChildren(): ?RecursiveFilterIterator { return new static($this->inner_()->getChildren()); }
}
class RecursiveCallbackFilterIterator extends CallbackFilterIterator implements RecursiveIterator
{
    public function __construct(RecursiveIterator $iterator, callable $callback) { parent::__construct($iterator, $callback); }
    public function hasChildren(): bool { return $this->inner_()->hasChildren(); }
    public function getChildren(): RecursiveCallbackFilterIterator { return new static($this->inner_()->getChildren(), $this->callback_()); }
}
class ParentIterator extends RecursiveFilterIterator
{
    public function __construct(RecursiveIterator $iterator) { $this->start_($iterator); }
    public function accept(): bool { return $this->inner_()->hasChildren(); }
}
class RegexIterator extends FilterIterator
{
    const USE_KEY = 1;
    const INVERT_MATCH = 2;
    const MATCH = 0;
    const GET_MATCH = 1;
    const ALL_MATCHES = 2;
    const SPLIT = 3;
    const REPLACE = 4;
    public ?string $replacement = null;
    private string $pattern = '';
    private int $mode = 0;
    private int $flags = 0;
    private int $pregFlags = 0;

    public function __construct(Iterator $iterator, string $pattern, int $mode = RegexIterator::MATCH, int $flags = 0, int $pregFlags = 0)
    {
        if ($mode < 0 || $mode > 4) {
            throw new InvalidArgumentException('RegexIterator::__construct(): Argument #3 ($mode) must be RegexIterator::MATCH, RegexIterator::GET_MATCH, RegexIterator::ALL_MATCHES, RegexIterator::SPLIT, or RegexIterator::REPLACE');
        }
        [$this->pattern, $this->mode, $this->flags, $this->pregFlags] = [$pattern, $mode, $flags, $pregFlags];
        $this->start_($iterator);
    }
    protected function settings_(): array { return [$this->pattern, $this->mode, $this->flags, $this->pregFlags]; }
    public function dump_(): array { return ['replacement' => $this->replacement]; }
    public function accept(): bool
    {
        if (!$this->isAt_()) {
            return false;
        }
        $usesKey = ($this->flags & self::USE_KEY) !== 0;
        if (!$usesKey && is_array(IteratorIterator::current())) {
            return false;
        }
        $subject = (string) ($usesKey ? IteratorIterator::key() : IteratorIterator::current());
        $found = null;
        switch ($this->mode) {
            case self::MATCH:
                $isAccepted = preg_match($this->pattern, $subject) > 0;
                break;
            case self::GET_MATCH:
                $isAccepted = preg_match($this->pattern, $subject, $found, $this->pregFlags) > 0;
                $this->set_($found, IteratorIterator::key());
                break;
            case self::ALL_MATCHES:
                $isAccepted = preg_match_all($this->pattern, $subject, $found, $this->pregFlags === 0 ? PREG_PATTERN_ORDER : $this->pregFlags) > 0;
                $this->set_($found, IteratorIterator::key());
                break;
            case self::SPLIT:
                $found = preg_split($this->pattern, $subject, -1, $this->pregFlags);
                $isAccepted = count($found) > 1;
                $this->set_($found, IteratorIterator::key());
                break;
            default:
                $result = preg_replace($this->pattern, (string) $this->replacement, $subject, -1, $count);
                $isAccepted = $count > 0;
                $usesKey ? $this->set_(IteratorIterator::current(), $result) : $this->set_($result, IteratorIterator::key());
        }
        return ($this->flags & self::INVERT_MATCH) !== 0 ? !$isAccepted : $isAccepted;
    }
    public function getMode(): int { return $this->mode; }
    public function setMode(int $mode): void
    {
        $this->mode = $mode < 0 || $mode > 4 ? throw new ValueError('RegexIterator::setMode(): Argument #1 ($mode) must be RegexIterator::MATCH, RegexIterator::GET_MATCH, RegexIterator::ALL_MATCHES, RegexIterator::SPLIT, or RegexIterator::REPLACE') : $mode;
    }
    public function getFlags(): int { return $this->flags; }
    public function setFlags(int $flags): void { $this->flags = $flags; }
    public function getPregFlags(): int { return $this->pregFlags; }
    public function setPregFlags(int $pregFlags): void { $this->pregFlags = $pregFlags; }
    public function getRegex(): string { return $this->pattern; }
}
class RecursiveRegexIterator extends RegexIterator implements RecursiveIterator
{
    public function __construct(RecursiveIterator $iterator, string $pattern, int $mode = RecursiveRegexIterator::MATCH, int $flags = 0, int $pregFlags = 0) { parent::__construct($iterator, $pattern, $mode, $flags, $pregFlags); }
    public function accept(): bool { return $this->isAt_() && ($this->inner_()->hasChildren() ? count((array) IteratorIterator::current()) > 0 : parent::accept()); }
    public function hasChildren(): bool { return $this->inner_()->hasChildren(); }
    public function getChildren(): RecursiveRegexIterator { return new static($this->inner_()->getChildren(), ...$this->settings_()); }
}

class LimitIterator extends IteratorIterator
{
    private int $offset = 0;
    private int $limit = -1;

    public function __construct(Iterator $iterator, int $offset = 0, int $limit = -1)
    {
        if ($offset < 0) {
            throw new ValueError('LimitIterator::__construct(): Argument #2 ($offset) must be greater than or equal to 0');
        }
        if ($limit < -1) {
            throw new ValueError('LimitIterator::__construct(): Argument #3 ($limit) must be greater than or equal to -1');
        }
        [$this->offset, $this->limit] = [$offset, $limit];
        $this->start_($iterator);
    }
    private function isWithin_(int $position): bool { return $this->limit === -1 || $position - $this->offset < $this->limit; }
    public function seek(int $offset): int
    {
        $this->forget_();
        if ($offset < $this->offset) {
            throw new OutOfBoundsException("Cannot seek to {$offset} which is below the offset {$this->offset}");
        }
        if (!$this->isWithin_($offset)) {
            throw new OutOfBoundsException("Cannot seek to {$offset} which is behind offset {$this->offset} plus count {$this->limit}");
        }
        $inner = $this->inner_();
        if ($offset !== $this->position_() && $inner instanceof SeekableIterator) {
            $inner->seek($offset);
            $this->position_($offset);
            if ($this->isWithin_($offset) && $inner->valid()) {
                $this->fetch_(false);
            }
            return $offset;
        }
        if ($offset < $this->position_()) {
            $this->rewind_();
        }
        while ($offset > $this->position_() && $inner->valid()) {
            $this->next_();
        }
        if ($inner->valid()) {
            $this->fetch_();
        }
        return $this->position_();
    }
    public function rewind(): void { $this->rewind_(); $this->seek($this->offset); }
    public function valid(): bool { return $this->isWithin_($this->position_()) && $this->isAt_(); }
    public function next(): void
    {
        $this->next_();
        if ($this->isWithin_($this->position_())) {
            $this->fetch_();
        }
    }
    public function getPosition(): int { return $this->position_(); }
}
class InfiniteIterator extends IteratorIterator
{
    public function __construct(Iterator $iterator) { $this->start_($iterator); }
    public function next(): void
    {
        $this->next_();
        if ($this->inner_()->valid()) {
            $this->fetch_(false);
        } else {
            $this->rewind_();
            if ($this->inner_()->valid()) {
                $this->fetch_(false);
            }
        }
    }
}
class NoRewindIterator extends IteratorIterator
{
    public function __construct(Iterator $iterator) { $this->start_($iterator); }
    public function rewind(): void {}
    public function valid(): bool { return $this->inner_()->valid(); }
    public function key(): mixed { return $this->inner_()->key(); }
    /** The current element of an iterator of the program, which is asked only once for it. */
    private ?array $asked = null;
    public function current(): mixed
    {
        $inner = $this->inner_();
        if (!\TlaPhp\declared_in($inner::class, 'current')) {
            return $inner->current();
        }
        $this->asked ??= [$inner->current()];
        return $this->asked[0];
    }
    public function next(): void { $this->asked = null; $this->inner_()->next(); }
}
class AppendIterator extends IteratorIterator
{
    private array $iterators = [];
    private int $at = 0;

    public function __construct() { $this->made_(); }
    private function enter_(): bool
    {
        $this->forget_();
        $this->leave_($this->iterators[$this->at] ?? null);
        if (!isset($this->iterators[$this->at])) {
            return false;
        }
        $this->rewind_();
        return true;
    }
    private function find_(): void
    {
        while (!$this->hasInner_() || !$this->inner_()->valid()) {
            $this->at++;
            if (!$this->enter_()) {
                return;
            }
        }
        $this->fetch_(false);
    }
    private function hasInner_(): bool { return isset($this->iterators[$this->at]); }
    public function append(Iterator $iterator): void
    {
        $this->check_();
        $wasOver = $this->iterators === [] || !$this->hasInner_() || !$this->inner_()->valid();
        $this->iterators[] = $iterator;
        if ($wasOver) {
            $this->at = count($this->iterators) - 1;
            $this->enter_();
            $this->find_();
        }
    }
    public function rewind(): void
    {
        $this->check_();
        $this->at = 0;
        if ($this->enter_()) {
            $this->find_();
        }
    }
    public function valid(): bool { $this->check_(); return $this->isAt_(); }
    public function current(): mixed
    {
        $this->check_();
        return $this->hasInner_() && $this->fetch_() ? parent::current() : null;
    }
    public function key(): mixed { $this->check_(); return $this->hasInner_() ? parent::key() : null; }
    public function getInnerIterator(): ?Iterator { $this->check_(); return $this->iterators[$this->at] ?? null; }
    public function next(): void
    {
        $this->check_();
        if (!$this->hasInner_()) {
            return;
        }
        if ($this->inner_()->valid()) {
            $this->next_();
        }
        $this->find_();
    }
    public function getIteratorIndex(): ?int { $this->check_(); return $this->hasInner_() ? $this->at : null; }
    public function getArrayIterator(): ArrayIterator { $this->check_(); return new ArrayIterator($this->iterators); }
}
class CachingIterator extends IteratorIterator implements ArrayAccess, Countable, Stringable
{
    const CALL_TOSTRING = 1;
    const CATCH_GET_CHILD = 16;
    const TOSTRING_USE_KEY = 2;
    const TOSTRING_USE_CURRENT = 4;
    const TOSTRING_USE_INNER = 8;
    const FULL_CACHE = 256;
    private int $flags = 1;
    private bool $isValid = false;
    private array $cache = [];
    private string $text = '';

    public function __construct(Iterator $iterator, int $flags = CachingIterator::CALL_TOSTRING)
    {
        $this->checkFlags_($flags, '__construct(): Argument #2');
        $this->flags = $flags;
        $this->start_($iterator);
    }
    private function checkFlags_(int $flags, string $where): void
    {
        if (count(array_filter([1, 2, 4, 8], static fn (int $flag) => ($flags & $flag) !== 0)) > 1) {
            throw new ValueError("CachingIterator::{$where} (\$flags) must contain only one of CachingIterator::CALL_TOSTRING, CachingIterator::TOSTRING_USE_KEY, CachingIterator::TOSTRING_USE_CURRENT, or CachingIterator::TOSTRING_USE_INNER");
        }
    }
    protected function flags_(): int { return $this->flags; }
    protected function cacheChildren_(): void {}
    private function advance_(): void
    {
        $this->isValid = $this->fetch_();
        if (!$this->isValid) {
            return;
        }
        if (($this->flags & self::FULL_CACHE) !== 0) {
            $this->cache[IteratorIterator::key()] = IteratorIterator::current();
        }
        $this->cacheChildren_();
        if (($this->flags & (self::CALL_TOSTRING | self::TOSTRING_USE_INNER)) !== 0) {
            $this->text = (string) (($this->flags & self::TOSTRING_USE_INNER) !== 0 ? $this->inner_() : IteratorIterator::current());
        }
        $this->next_(false);
    }
    public function rewind(): void { $this->rewind_(); $this->cache = []; $this->advance_(); }
    public function valid(): bool { $this->inner_(); return $this->isValid; }
    public function next(): void { $this->advance_(); }
    public function hasNext(): bool { return $this->inner_()->valid(); }
    public function __toString(): string
    {
        $this->inner_();
        return match (true) {
            ($this->flags & 15) === 0 => throw new BadMethodCallException(static::class . ' does not fetch string value (see CachingIterator::__construct)'),
            ($this->flags & self::TOSTRING_USE_KEY) !== 0 => (string) IteratorIterator::key(),
            ($this->flags & self::TOSTRING_USE_CURRENT) !== 0 => (string) IteratorIterator::current(),
            default => $this->text,
        };
    }
    public function getFlags(): int { return $this->flags & 0xffff; }
    public function setFlags(int $flags): void
    {
        $this->checkFlags_($flags, 'setFlags(): Argument #1');
        if (($this->flags & self::CALL_TOSTRING) !== 0 && ($flags & self::CALL_TOSTRING) === 0) {
            throw new InvalidArgumentException('Unsetting flag CALL_TO_STRING is not possible');
        }
        if (($this->flags & self::TOSTRING_USE_INNER) !== 0 && ($flags & self::TOSTRING_USE_INNER) === 0) {
            throw new InvalidArgumentException('Unsetting flag TOSTRING_USE_INNER is not possible');
        }
        if (($flags & self::FULL_CACHE) !== 0 && ($this->flags & self::FULL_CACHE) === 0) {
            $this->cache = [];
        }
        $this->flags = $flags & 0xffff;
    }
    private function full_(): void
    {
        if (($this->flags & self::FULL_CACHE) === 0) {
            throw new BadMethodCallException(static::class . ' does not use a full cache (see CachingIterator::__construct)');
        }
    }
    public function getCache(): array { $this->full_(); return $this->cache; }
    private function key_(mixed $key, string $method): string
    {
        if (is_array($key) || (is_object($key) && !$key instanceof Stringable)) {
            throw new TypeError("CachingIterator::{$method}(): Argument #1 (\$key) must be of type string, " . get_debug_type($key) . ' given');
        }
        if ($key === null) {
            \TlaPhp\deprecated("CachingIterator::{$method}(): Passing null to parameter #1 (\$key) of type string is deprecated");
        }
        $key = (string) $key;
        $this->full_();
        return $key;
    }
    public function offsetGet($key): mixed
    {
        $key = $this->key_($key, 'offsetGet');
        if (!array_key_exists($key, $this->cache)) {
            \TlaPhp\warn("Undefined array key \"{$key}\"");
            return null;
        }
        return $this->cache[$key];
    }
    public function offsetSet($key, mixed $value): void { $this->cache[$this->key_($key, 'offsetSet')] = $value; }
    public function offsetUnset($key): void { unset($this->cache[$this->key_($key, 'offsetUnset')]); }
    public function offsetExists($key): bool { return array_key_exists($this->key_($key, 'offsetExists'), $this->cache); }
    public function count(): int { $this->full_(); return count($this->cache); }
}
class RecursiveCachingIterator extends CachingIterator implements RecursiveIterator
{
    private ?RecursiveCachingIterator $children = null;
    public function __construct(Iterator $iterator, int $flags = RecursiveCachingIterator::CALL_TOSTRING)
    {
        if (!$iterator instanceof RecursiveIterator && \TlaPhp\is_command_line()) {
            throw new TypeError('RecursiveCachingIterator::__construct(): Argument #1 ($iterator) must be of type RecursiveIterator, ' . get_debug_type($iterator) . ' given');
        }
        parent::__construct($iterator, $flags);
    }
    protected function cacheChildren_(): void
    {
        $this->children = null;
        try {
            if ($this->inner_()->hasChildren()) {
                $this->children = new RecursiveCachingIterator($this->inner_()->getChildren(), $this->flags_() & 0xffff);
            }
        } catch (Throwable $error) {
            if (($this->flags_() & self::CATCH_GET_CHILD) === 0) {
                throw $error;
            }
        }
    }
    public function hasChildren(): bool { return $this->children !== null; }
    public function getChildren(): ?RecursiveCachingIterator { return $this->children; }
}

class RecursiveIteratorIterator implements OuterIterator
{
    const LEAVES_ONLY = 0;
    const SELF_FIRST = 1;
    const CHILD_FIRST = 2;
    const CATCH_GET_CHILD = 16;
    /** @var list<array{RecursiveIterator, string}> each level, with what comes next in it */
    private array $levels = [];
    private int $mode = 0;
    private int $flags = 0;
    private int $maxDepth = -1;
    private bool $isIterating = false;

    public function __construct(Traversable $iterator, int $mode = RecursiveIteratorIterator::LEAVES_ONLY, int $flags = 0) { $this->start_($iterator, $mode, $flags); }
    public function dump_(): array { return []; }
    protected function start_(Traversable $iterator, int $mode, int $flags): void
    {
        $iterator = self::inside_($iterator);
        if (!$iterator instanceof RecursiveIterator) {
            throw new InvalidArgumentException('An instance of RecursiveIterator or IteratorAggregate creating it is required');
        }
        [$this->mode, $this->flags, $this->levels] = [$mode, $flags, [[$iterator, 'start']]];
    }
    protected static function inside_(object $iterator): object
    {
        if (!$iterator instanceof IteratorAggregate) {
            return $iterator;
        }
        $inner = $iterator->getIterator();
        return $inner instanceof Traversable ? $inner : throw new LogicException($iterator::class . '::getIterator() must return an object that implements Traversable');
    }
    private function check_(): void
    {
        if ($this->levels === []) {
            throw new Error('The object is in an invalid state as the parent constructor was not called');
        }
    }
    private function pass_(Throwable $error, bool $goesOn = false): void
    {
        if ($goesOn) {
            $this->levels[count($this->levels) - 1][1] = 'next';
        }
        if (($this->flags & self::CATCH_GET_CHILD) === 0) {
            throw $error;
        }
    }
    private function forward_(): void
    {
        while (true) {
            $level = count($this->levels) - 1;
            [$iterator, $state] = $this->levels[$level];
            if ($state === 'next' || $state === 'start') {
                if ($state === 'next') {
                    try {
                        $iterator->next();
                    } catch (Throwable $error) {
                        $this->pass_($error);
                    }
                    // It may have gone somewhere else by itself.
                    $level = count($this->levels) - 1;
                    $iterator = $this->levels[$level][0];
                }
                $isValid = $iterator->valid();
                if (($this->levels[$level][0] ?? null) !== $iterator || count($this->levels) - 1 !== $level) {
                    return;
                }
                if (!$isValid) {
                    if ($level === 0) {
                        return;
                    }
                    try {
                        $this->endChildren();
                    } catch (Throwable $error) {
                        $this->pass_($error);
                    }
                    if (count($this->levels) - 1 === $level && $this->levels[$level][0] === $iterator) {
                        array_pop($this->levels);
                    }
                    continue;
                }
                $this->levels[$level][1] = $state = 'test';
            }
            if ($state === 'test') {
                $hasChildren = false;
                try {
                    $hasChildren = $this->callHasChildren();
                } catch (Throwable $error) {
                    $this->pass_($error, true);
                }
                $level = count($this->levels) - 1;
                if ($hasChildren) {
                    if ($this->maxDepth === -1 || $this->maxDepth > $level) {
                        $this->levels[$level][1] = $this->mode === self::SELF_FIRST ? 'self' : 'child';
                        continue;
                    }
                    if ($this->mode === self::LEAVES_ONLY) {
                        $this->levels[$level][1] = 'next';
                        continue;
                    }
                }
                try {
                    $this->nextElement();
                } catch (Throwable $error) {
                    $this->pass_($error, true);
                }
                $this->levels[count($this->levels) - 1][1] = 'next';
                return;
            }
            if ($state === 'self') {
                try {
                    $this->nextElement();
                } finally {
                    $this->levels[count($this->levels) - 1][1] = $this->mode === self::SELF_FIRST ? 'child' : 'next';
                }
                return;
            }
            try {
                $child = $this->callGetChildren();
            } catch (Throwable $error) {
                $this->pass_($error);
                $this->levels[count($this->levels) - 1][1] = 'next';
                continue;
            }
            if (!$child instanceof RecursiveIterator) {
                throw new UnexpectedValueException('Objects returned by RecursiveIterator::getChildren() must implement RecursiveIterator');
            }
            $this->levels[count($this->levels) - 1][1] = $this->mode === self::CHILD_FIRST ? 'self' : 'next';
            $this->levels[] = [$child, 'start'];
            $child->rewind();
            try {
                $this->beginChildren();
            } catch (Throwable $error) {
                $this->pass_($error);
            }
        }
    }
    /** What a loop does first. */
    public function ready_(): void
    {
        if ($this->levels === []) {
            throw new Error('Object is not initialized');
        }
    }
    public function rewind(): void
    {
        $this->check_();
        while (count($this->levels) > 1) {
            array_pop($this->levels);
            $this->endChildren();
        }
        $this->levels[0][1] = 'start';
        $this->levels[0][0]->rewind();
        if (!$this->isIterating) {
            $this->beginIteration();
        }
        $this->isIterating = true;
        $this->forward_();
    }
    public function valid(): bool
    {
        for ($level = count($this->levels) - 1; $level >= 0; $level--) {
            if ($this->levels[$level][0]->valid()) {
                return true;
            }
        }
        if ($this->isIterating) {
            $this->endIteration();
            $this->isIterating = false;
        }
        return false;
    }
    public function key(): mixed { $this->check_(); return $this->levels[count($this->levels) - 1][0]->key(); }
    public function current(): mixed { $this->check_(); return $this->levels[count($this->levels) - 1][0]->current(); }
    public function next(): void { $this->check_(); $this->forward_(); }
    public function getDepth(): int { return max(0, count($this->levels) - 1); }
    public function getSubIterator(?int $level = null): ?RecursiveIterator { ($level ?? 0) === 0 && $this->check_(); return $this->levels[$level ?? count($this->levels) - 1][0] ?? null; }
    public function getInnerIterator(): RecursiveIterator { $this->check_(); return $this->levels[count($this->levels) - 1][0]; }
    public function beginIteration() {}
    public function endIteration() {}
    public function callHasChildren(): bool { return $this->levels !== [] && $this->levels[count($this->levels) - 1][0]->hasChildren(); }
    public function callGetChildren(): ?RecursiveIterator { $this->check_(); return $this->levels[count($this->levels) - 1][0]->getChildren(); }
    public function beginChildren() {}
    public function endChildren() {}
    public function nextElement() {}
    public function setMaxDepth(int $maxDepth = -1): void { $this->maxDepth = $maxDepth < -1 ? throw new ValueError('RecursiveIteratorIterator::setMaxDepth(): Argument #1 ($maxDepth) must be greater than or equal to -1') : $maxDepth; }
    public function getMaxDepth(): int|false { return $this->maxDepth === -1 ? false : $this->maxDepth; }
}
class RecursiveTreeIterator extends RecursiveIteratorIterator
{
    const BYPASS_CURRENT = 4;
    const BYPASS_KEY = 8;
    const PREFIX_LEFT = 0;
    const PREFIX_MID_HAS_NEXT = 1;
    const PREFIX_MID_LAST = 2;
    const PREFIX_END_HAS_NEXT = 3;
    const PREFIX_END_LAST = 4;
    const PREFIX_RIGHT = 5;
    private int $treeFlags = 8;
    private array $prefix = ['', '| ', '  ', '|-', '\\-', ''];
    private string $postfix = '';

    public function __construct($iterator, int $flags = RecursiveTreeIterator::BYPASS_KEY, int $cachingIteratorFlags = CachingIterator::CATCH_GET_CHILD, int $mode = RecursiveTreeIterator::SELF_FIRST)
    {
        $iterator = self::inside_($iterator);
        $this->treeFlags = $flags;
        $this->start_(new RecursiveCachingIterator($iterator, $cachingIteratorFlags), $mode, $flags);
    }
    public function key(): mixed
    {
        $key = parent::key();
        return ($this->treeFlags & self::BYPASS_KEY) !== 0 ? $key : $this->getPrefix() . $key . $this->postfix;
    }
    public function current(): mixed
    {
        if (($this->treeFlags & self::BYPASS_CURRENT) !== 0) {
            return parent::current();
        }
        $entry = parent::current();
        return $entry === null ? null : $this->getPrefix() . $this->getEntry() . $this->postfix;
    }
    public function getPrefix(): string
    {
        $text = $this->prefix[0];
        $depth = $this->getDepth();
        for ($level = 0; $level < $depth; $level++) {
            $text .= $this->prefix[$this->getSubIterator($level)->hasNext() ? 1 : 2];
        }
        return $text . $this->prefix[$this->getSubIterator($depth)->hasNext() ? 3 : 4] . $this->prefix[5];
    }
    public function setPostfix(string $postfix): void { $this->postfix = $postfix; }
    public function setPrefixPart(int $part, string $value): void { $this->prefix[$part] = $part < 0 || $part > 5 ? throw new ValueError('RecursiveTreeIterator::setPrefixPart(): Argument #1 ($part) must be a RecursiveTreeIterator::PREFIX_* constant') : $value; }
    public function getEntry(): string
    {
        $entry = parent::current();
        return is_array($entry) ? 'Array' : (string) $entry;
    }
    public function getPostfix(): string { return $this->postfix; }
}

class MultipleIterator implements Iterator
{
    const MIT_NEED_ANY = 0;
    const MIT_NEED_ALL = 1;
    const MIT_KEYS_NUMERIC = 0;
    const MIT_KEYS_ASSOC = 2;
    /** @var list<array{Iterator, int|string|null}> */
    private array $iterators = [];
    private int $flags = 1;

    public function __construct(int $flags = MultipleIterator::MIT_NEED_ALL | MultipleIterator::MIT_KEYS_NUMERIC) { $this->flags = $flags; }
    public function dump_(): array { return ["\0SplObjectStorage\0storage" => array_map(static fn (array $entry) => ['obj' => $entry[0], 'inf' => $entry[1]], $this->iterators)]; }
    public function __debugInfo(): array { return $this->dump_(); }
    public function getFlags(): int { return $this->flags; }
    public function setFlags(int $flags): void { $this->flags = $flags; }
    /** What $iterators[$iterator] = $info and unset() do, though the class is not an ArrayAccess. */
    public function put_(object $iterator, mixed $info): void
    {
        if (!$iterator instanceof Iterator) {
            throw new TypeError('Can only attach objects that implement the Iterator interface');
        }
        $this->detachIterator($iterator);
        $this->iterators[] = [$iterator, $info];
    }
    public function drop_(object $iterator): void { $this->detachIterator($iterator); }
    public function attachIterator(Iterator $iterator, string|int|null $info = null): void
    {
        $at = count($this->iterators);
        foreach ($this->iterators as $index => [$other, $name]) {
            if ($info !== null && $name === $info) {
                throw new InvalidArgumentException('Key duplication error');
            }
            $at = $other === $iterator ? $index : $at;
        }
        $this->iterators[$at] = [$iterator, $info];
    }
    public function detachIterator(Iterator $iterator): void { $this->iterators = array_values(array_filter($this->iterators, static fn (array $entry) => $entry[0] !== $iterator)); }
    public function containsIterator(Iterator $iterator): bool { return array_filter($this->iterators, static fn (array $entry) => $entry[0] === $iterator) !== []; }
    public function countIterators(): int { return count($this->iterators); }
    public function rewind(): void
    {
        foreach ($this->iterators as [$iterator]) {
            $iterator->rewind();
        }
    }
    public function valid(): bool
    {
        if ($this->iterators === []) {
            return false;
        }
        $needsAll = ($this->flags & self::MIT_NEED_ALL) !== 0;
        foreach ($this->iterators as [$iterator]) {
            if ($iterator->valid() !== $needsAll) {
                return !$needsAll;
            }
        }
        return $needsAll;
    }
    public function next(): void
    {
        foreach ($this->iterators as [$iterator]) {
            $iterator->next();
        }
    }
    private function all_(string $method): array
    {
        if ($this->iterators === []) {
            throw new RuntimeException("Called {$method}() on an invalid iterator");
        }
        $all = [];
        foreach ($this->iterators as [$iterator, $info]) {
            if ($iterator->valid()) {
                $value = $iterator->{$method}();
            } elseif (($this->flags & self::MIT_NEED_ALL) !== 0) {
                throw new RuntimeException("Called {$method}() with non valid sub iterator");
            } else {
                $value = null;
            }
            if (($this->flags & self::MIT_KEYS_ASSOC) !== 0) {
                $all[$info ?? throw new InvalidArgumentException('Sub-Iterator is associated with NULL')] = $value;
            } else {
                $all[] = $value;
            }
        }
        return $all;
    }
    public function current(): array { return $this->all_('current'); }
    public function key(): array { return $this->all_('key'); }
}

/** A file of the project. */
class SplFileInfo implements Stringable
{
    protected string $path_ = '';
    public function __construct(string $filename) { $this->path_ = $filename; }
    public function getPathname(): string { return $this->path_; }
    public function getFilename(): string { return basename($this->path_); }
    public function getBasename(string $suffix = ''): string { return basename($this->path_, $suffix); }
    public function getExtension(): string { return pathinfo($this->path_, PATHINFO_EXTENSION); }
    public function getPath(): string { return str_contains($this->path_, '/') ? dirname($this->path_) : ''; }
    public function getRealPath(): string|false { return realpath($this->path_); }
    public function getFileInfo(?string $class = null): SplFileInfo { return new ($class ?? SplFileInfo::class)($this->path_); }
    public function isFile(): bool { return is_file($this->path_); }
    public function isDir(): bool { return is_dir($this->path_); }
    public function isLink(): bool { return false; }
    public function isReadable(): bool { return is_readable($this->path_); }
    public function isWritable(): bool { return is_writable($this->path_); }
    public function isExecutable(): bool { return is_executable($this->path_); }
    public function getSize(): int|false { return filesize($this->path_); }
    public function getMTime(): int|false { return filemtime($this->path_); }
    public function getCTime(): int|false { return filectime($this->path_); }
    public function getATime(): int|false { return fileatime($this->path_); }
    public function getPerms(): int|false { return fileperms($this->path_); }
    public function getType(): string|false { return is_dir($this->path_) ? 'dir' : 'file'; }
    public function getPathInfo(?string $class = null): ?SplFileInfo { return new ($class ?? SplFileInfo::class)($this->getPath()); }
    public function openFile(string $mode = 'r', bool $useIncludePath = false, $context = null): SplFileObject { return new SplFileObject($this->path_, $mode); }
    public function __toString(): string { return $this->path_; }
}
class SplFileObject extends SplFileInfo implements RecursiveIterator, SeekableIterator
{
    const DROP_NEW_LINE = 1;
    const READ_AHEAD = 2;
    const SKIP_EMPTY = 4;
    const READ_CSV = 8;
    private mixed $stream_;
    private int $flags_ = 0;
    private int $line_ = 0;
    private mixed $current_ = false;
    private array $csv_ = [',', '"', '\\'];

    public function __construct(string $filename, string $mode = 'r', bool $useIncludePath = false, $context = null)
    {
        parent::__construct($filename);
        if (!str_starts_with($filename, 'php://') && is_dir($filename)) {
            throw new LogicException('Cannot use SplFileObject with directories');
        }
        $this->stream_ = fopen($filename, $mode);
        if ($this->stream_ === false) {
            throw new RuntimeException("SplFileObject::__construct({$filename}): Failed to open stream: No such file or directory");
        }
    }
    public function eof(): bool { return feof($this->stream_); }
    public function fgets(): string
    {
        $line = fgets($this->stream_);
        if ($line === false) {
            throw new RuntimeException("Cannot read from file {$this->getFilename()}");
        }
        $this->line_++;
        return $line;
    }
    public function fread(int $length): string|false { return fread($this->stream_, $length); }
    public function fgetc(): string|false { return fgetc($this->stream_); }
    public function fgetcsv(?string $separator = null, ?string $enclosure = null, ?string $escape = null): array|false { return fgetcsv($this->stream_, null, $separator ?? $this->csv_[0], $enclosure ?? $this->csv_[1], $escape ?? $this->csv_[2]); }
    public function fputcsv(array $fields, ?string $separator = null, ?string $enclosure = null, ?string $escape = null, string $eol = "\n"): int|false { return fputcsv($this->stream_, $fields, $separator ?? $this->csv_[0], $enclosure ?? $this->csv_[1], $escape ?? $this->csv_[2], $eol); }
    public function setCsvControl(string $separator = ',', string $enclosure = '"', string $escape = '\\'): void { $this->csv_ = [$separator, $enclosure, $escape]; }
    public function getCsvControl(): array { return $this->csv_; }
    public function flock(int $operation, &$wouldBlock = null): bool { return flock($this->stream_, $operation); }
    public function fflush(): bool { return true; }
    public function ftell(): int|false { return ftell($this->stream_); }
    public function fseek(int $offset, int $whence = SEEK_SET): int { return fseek($this->stream_, $offset, $whence); }
    public function fpassthru(): int { return fpassthru($this->stream_); }
    public function fwrite(string $data, ?int $length = null): int|false { return fwrite($this->stream_, $length === null ? $data : substr($data, 0, $length)); }
    public function fstat(): array { return fstat($this->stream_); }
    public function ftruncate(int $size): bool { return ftruncate($this->stream_, $size); }
    public function setFlags(int $flags): void { $this->flags_ = $flags; }
    public function getFlags(): int { return $this->flags_; }
    public function setMaxLineLen(int $maxLength): void { \TlaPhp\unsupported('SplFileObject::setMaxLineLen() is not modelled'); }
    public function getMaxLineLen(): int { return 0; }
    public function hasChildren(): false { return false; }
    public function getChildren(): null { return null; }

    private function read_(): void
    {
        do {
            $line = fgets($this->stream_);
            $isSkipped = $line !== false && rtrim($line, "\r\n") === '' && ($this->flags_ & 7) === 7;
            $this->line_ += (int) ($isSkipped && ($this->flags_ & self::READ_CSV) !== 0);
        } while ($isSkipped);
        if ($line === false) {
            $this->current_ = ($this->flags_ & self::READ_AHEAD) !== 0 ? false : '';
        } else {
            $this->current_ = ($this->flags_ & self::DROP_NEW_LINE) !== 0 ? rtrim($line, "\r\n") : $line;
        }
        if (($this->flags_ & self::READ_CSV) !== 0 && is_string($this->current_)) {
            $this->current_ = str_getcsv(rtrim($this->current_, "\r\n"), ...$this->csv_);
        }
    }
    public function rewind(): void
    {
        rewind($this->stream_);
        $this->line_ = 0;
        $this->current_ = null;
        if (($this->flags_ & self::READ_AHEAD) !== 0) {
            $this->read_();
        }
    }
    public function valid(): bool { return ($this->flags_ & self::READ_AHEAD) !== 0 ? $this->current() !== false : ($this->current_ !== null && $this->current_ !== false) || !feof($this->stream_); }
    public function current(): string|array|false
    {
        if ($this->current_ === null || ($this->current_ === false && !feof($this->stream_))) {
            $this->read_();
        }
        return $this->current_ ?? false;
    }
    public function key(): int { return $this->line_; }
    public function next(): void
    {
        if ($this->current_ === null) {
            $this->read_();
        }
        $this->current_ = null;
        $this->line_++;
        if (($this->flags_ & self::READ_AHEAD) !== 0) {
            $this->read_();
        }
    }
    public function seek(int $line): void
    {
        if ($line < 0) {
            throw new ValueError('SplFileObject::seek(): Argument #1 ($line) must be greater than or equal to 0');
        }
        $this->rewind();
        for ($at = 0; $at < $line && $this->valid(); $at++) {
            $this->current();
            $this->next();
        }
    }
    public function getCurrentLine(): string { return $this->fgets(); }
    public function __toString(): string { $line = $this->current(); return is_array($line) ? implode(',', $line) : (string) $line; }
}
class SplTempFileObject extends SplFileObject
{
    public function __construct(int $maxMemory = 2097152) { parent::__construct('php://temp', 'wb'); }
}
class DirectoryIterator extends SplFileInfo implements SeekableIterator
{
    protected string $directory_ = '';
    protected array $names_ = [];
    protected int $at_ = 0;
    public function __construct(string $directory)
    {
        $this->directory_ = rtrim($directory, '/');
        $names = is_dir($directory) ? scandir($directory) : throw new UnexpectedValueException(static::class . "::__construct({$directory}): Failed to open directory: No such file or directory");
        $this->names_ = array_values(array_filter($names, fn (string $name) => !$this->skips_($name)));
        $this->place_();
    }
    protected function skips_(string $name): bool { return false; }
    protected function place_(): void { $this->path_ = isset($this->names_[$this->at_]) ? "{$this->directory_}/{$this->names_[$this->at_]}" : ''; }
    public function isDot(): bool { return in_array($this->names_[$this->at_] ?? null, ['.', '..'], true); }
    public function current(): mixed { return $this; }
    public function key(): mixed { return $this->at_; }
    public function next(): void { $this->at_++; $this->place_(); }
    public function rewind(): void { $this->at_ = 0; $this->place_(); }
    public function valid(): bool { return isset($this->names_[$this->at_]); }
    public function seek(int $offset): void { $this->at_ = $offset; $this->place_(); }
}
class FilesystemIterator extends DirectoryIterator
{
    const CURRENT_MODE_MASK = 240;
    const CURRENT_AS_PATHNAME = 32;
    const CURRENT_AS_FILEINFO = 0;
    const CURRENT_AS_SELF = 16;
    const KEY_MODE_MASK = 3840;
    const KEY_AS_PATHNAME = 0;
    const FOLLOW_SYMLINKS = 16384;
    const KEY_AS_FILENAME = 256;
    const NEW_CURRENT_AND_KEY = 256;
    const OTHER_MODE_MASK = 28672;
    const SKIP_DOTS = 4096;
    const UNIX_PATHS = 8192;
    public function __construct(string $directory, protected int $flags_ = 4096) { parent::__construct($directory); }
    protected function skips_(string $name): bool { return $name === '.' || $name === '..'; }
    public function getFlags(): int { return $this->flags_; }
    public function setFlags(int $flags): void { $this->flags_ = $flags; }
    public function current(): mixed { return ($this->flags_ & 32) !== 0 ? $this->path_ : (($this->flags_ & 16) !== 0 ? $this : new SplFileInfo($this->path_)); }
    public function key(): mixed { return ($this->flags_ & 256) !== 0 ? $this->getFilename() : $this->path_; }
}
class RecursiveDirectoryIterator extends FilesystemIterator implements RecursiveIterator
{
    public string $sub_ = '';
    public function __construct(string $directory, int $flags = 0) { parent::__construct($directory, $flags); }
    protected function skips_(string $name): bool { return ($name === '.' || $name === '..') && ($this->flags_ & 4096) !== 0; }
    public function hasChildren(bool $allowLinks = false): bool { return !$this->isDot() && $this->isDir(); }
    public function getChildren(): RecursiveDirectoryIterator
    {
        $children = new static($this->path_, $this->flags_);
        $children->sub_ = ltrim("{$this->sub_}/{$this->getFilename()}", '/');
        return $children;
    }
    public function getSubPath(): string { return $this->sub_; }
    public function getSubPathname(): string { return ltrim("{$this->sub_}/{$this->getFilename()}", '/'); }
}
}

namespace {
/** Nothing runs in one here: libraries only ask whether they do. */
final class Fiber
{
    public function __construct(callable $callback) { \TlaPhp\fiber('construct', $this, [$callback]); }
    public function start(mixed ...$args): mixed { return \TlaPhp\fiber('start', $this, $args); }
    public function resume(mixed $value = null): mixed { return \TlaPhp\fiber('resume', $this, [$value]); }
    public function throw(Throwable $exception): mixed { return \TlaPhp\fiber('throw', $this, [$exception]); }
    public function isStarted(): bool { return \TlaPhp\fiber('isstarted', $this, []); }
    public function isSuspended(): bool { return \TlaPhp\fiber('issuspended', $this, []); }
    public function isRunning(): bool { return \TlaPhp\fiber('isrunning', $this, []); }
    public function isTerminated(): bool { return \TlaPhp\fiber('isterminated', $this, []); }
    public function getReturn(): mixed { return \TlaPhp\fiber('getreturn', $this, []); }
    public static function getCurrent(): ?Fiber { return \TlaPhp\fiber('current'); }
    public static function suspend(mixed $value = null): mixed { return \TlaPhp\fiber('suspend', $value); }
}
final class FiberError extends Error
{
    public function __construct() { throw new Error('The "FiberError" class is reserved for internal use and cannot be manually instantiated'); }
}
interface SessionHandlerInterface { public function open(string $path, string $name): bool; public function close(): bool; public function read(string $id): string|false; public function write(string $id, string $data): bool; public function destroy(string $id): bool; public function gc(int $max_lifetime): int|false; }
interface SessionIdInterface { public function create_sid(): string; }
interface SessionUpdateTimestampHandlerInterface { public function validateId(string $id): bool; public function updateTimestamp(string $id, string $data): bool; }
/** The handler of PHP, which keeps each session in a file. Who has it keeps the sessions with borders.php. */
class SessionHandler implements SessionHandlerInterface, SessionIdInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { \TlaPhp\unsupported('SessionHandler::read() is not modelled'); }
    public function write(string $id, string $data): bool { \TlaPhp\unsupported('SessionHandler::write() is not modelled'); }
    public function destroy(string $id): bool { \TlaPhp\unsupported('SessionHandler::destroy() is not modelled'); }
    public function gc(int $max_lifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
}
/**
 * An element of a document of XML that was read, or several of one name. It only knows the document and the way to
 * the element: PHP's own SimpleXML gives the answers. Writing to it is not modelled.
 */
class LibXMLError
{
    public int $level;
    public int $code;
    public int $column;
    public string $message;
    public string $file;
    public int $line;
}

class SimpleXMLElement implements Stringable, Countable, RecursiveIterator, ArrayAccess
{
    /** @var array{string, int, string, bool} the text, the options, and the namespace that was asked for */
    private array $document_;
    private array $steps_ = [];
    /** @var list<string>|null the names that a loop goes through */
    private ?array $keys_ = null;
    private int $at_ = 0;

    public function __construct(string $data, int $options = 0, bool $dataIsURL = false, string $namespaceOrPrefix = '', bool $isPrefix = false)
    {
        $this->document_ = [$dataIsURL ? file_get_contents($data) : $data, $options, $namespaceOrPrefix, $isPrefix];
        if (!\TlaPhp\is_xml($this->document_)) {
            throw new Exception('String could not be parsed as XML');
        }
    }
    private function ask_(string $question, mixed ...$args): mixed { return \TlaPhp\xml($this->document_, $this->steps_, $question, $args); }
    private function at_(array ...$steps): ?static
    {
        $all = [...$this->steps_, ...$steps];
        if (\TlaPhp\xml($this->document_, $all, 'exists', []) === null) {
            return null;
        }
        $made = (new ReflectionClass(static::class))->newInstanceWithoutConstructor();
        [$made->document_, $made->steps_] = [$this->document_, $all];
        return $made;
    }
    /** What a cast to another type, a number in a sum, and so on, sees. */
    public function cast_(string $type): mixed { return $this->ask_($type); }
    public function isEmpty_(string $question, mixed $name): bool { return $this->ask_($question, $name); }
    public function dump_(): array { return array_map(fn (array $member) => $this->show_($member), $this->ask_('members')); }
    private function show_(array $member): mixed
    {
        return match ($member[0]) {
            'element' => $this->at_(...$member[1]),
            'list' => array_map(fn (array $one) => $this->show_($one), $member[1]),
            'value' => $member[1],
        };
    }
    public function __get(string $name): mixed { return $this->at_(['property', $name]); }
    public function __isset(string $name): bool { return $this->ask_('has', $name); }
    public function __set(string $name, mixed $value): void { \TlaPhp\unsupported('Writing to a SimpleXMLElement is not modelled'); }
    public function __unset(string $name): void { \TlaPhp\unsupported('Writing to a SimpleXMLElement is not modelled'); }
    public function __toString(): string { return $this->ask_('text'); }
    public function getName(): string { return $this->ask_('name'); }
    public function count(): int { return $this->ask_('count'); }
    public function getNamespaces(bool $recursive = false): array { return $this->ask_('namespaces', $recursive); }
    public function getDocNamespaces(bool $recursive = false, bool $fromRoot = true): array|false { return $this->ask_('document_namespaces', $recursive, $fromRoot); }
    public function children(?string $namespaceOrPrefix = null, bool $isPrefix = false): ?static { return $this->at_(['children', $namespaceOrPrefix, $isPrefix]); }
    public function attributes(?string $namespaceOrPrefix = null, bool $isPrefix = false): ?static { return $this->at_(['attributes', $namespaceOrPrefix, $isPrefix]); }
    public function rewind(): void { [$this->keys_, $this->at_] = [$this->ask_('keys'), 0]; }
    public function valid(): bool { return isset($this->keys_[$this->at_]); }
    public function key(): string { return $this->keys_[$this->at_] ?? throw new Error('Iterator not initialized or already consumed'); }
    public function current(): static { return $this->valid() ? $this->at_(['nth', $this->at_]) : throw new Error('Iterator not initialized or already consumed'); }
    public function next(): void { $this->at_++; }
    public function hasChildren(): bool { return $this->valid() && $this->current()->children()->ask_('keys') !== []; }
    public function getChildren(): ?static { return $this->valid() ? $this->current() : null; }
    public function offsetExists(mixed $offset): bool { return $this->ask_('has_item', $offset); }
    public function offsetGet(mixed $offset): mixed { return $this->at_(['item', $offset]); }
    public function offsetSet(mixed $offset, mixed $value): void { \TlaPhp\unsupported('Writing to a SimpleXMLElement is not modelled'); }
    public function offsetUnset(mixed $offset): void { \TlaPhp\unsupported('Writing to a SimpleXMLElement is not modelled'); }
    public function addChild(string $qualifiedName, ?string $value = null, ?string $namespace = null): ?static { \TlaPhp\unsupported('Writing to a SimpleXMLElement is not modelled'); }
    public function addAttribute(string $qualifiedName, string $value, ?string $namespace = null): void { \TlaPhp\unsupported('Writing to a SimpleXMLElement is not modelled'); }
    public function registerXPathNamespace(string $prefix, string $namespace): bool
    {
        $this->steps_[] = ['prefix', $prefix, $namespace];
        return true;
    }
    public function xpath(string $expression): array|null|false
    {
        $found = $this->ask_('xpath', $expression);
        return is_int($found) ? array_map(fn (int $nth) => $this->at_(['xpath', $expression, $nth]), $found === 0 ? [] : range(0, $found - 1)) : $found;
    }
    public function asXML(?string $filename = null): string|bool
    {
        $text = $this->ask_('xml');
        return $filename === null || $text === false ? $text : file_put_contents($filename, $text) !== false;
    }
    public function saveXML(?string $filename = null): string|bool { return $this->asXML($filename); }
}
}

namespace Pdo {
class Mysql extends \PDO { const ATTR_USE_BUFFERED_QUERY = 1000; const ATTR_LOCAL_INFILE = 1001; const ATTR_INIT_COMMAND = 1002; const ATTR_COMPRESS = 1003; const ATTR_DIRECT_QUERY = 1004; const ATTR_FOUND_ROWS = 1005; const ATTR_IGNORE_SPACE = 1006; const ATTR_SSL_KEY = 1007; const ATTR_SSL_CERT = 1008; const ATTR_SSL_CA = 1009; const ATTR_SSL_CAPATH = 1010; const ATTR_SSL_CIPHER = 1011; const ATTR_SERVER_PUBLIC_KEY = 1012; const ATTR_MULTI_STATEMENTS = 1013; const ATTR_SSL_VERIFY_SERVER_CERT = 1014; const ATTR_LOCAL_INFILE_DIRECTORY = 1015; }
class Pgsql extends \PDO { const ATTR_DISABLE_PREPARES = 1000; const ATTR_RESULT_MEMORY_SIZE = 1001; const TRANSACTION_IDLE = 0; const TRANSACTION_ACTIVE = 1; const TRANSACTION_INTRANS = 2; const TRANSACTION_INERROR = 3; const TRANSACTION_UNKNOWN = 4; }
class Sqlite extends \PDO {}
}
