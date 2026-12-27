# Checking one class

`tla php` translates a class to TLA+, checks it, and reports in terms of the PHP.
It parses the file and never runs it. Properties are the state, the constructor
gives the initial states, and every public method that changes a property may be
called at any time with any of its arguments.

```php
use TlaPhp\Php\Attribute\{Invariant, Range};

final class Account
{
    private int $balance = 0;
    private int $held = 0;

    public function __construct(#[Range(0, 1)] private readonly int $limit) {}

    /** @param int<1, 3> $amount */
    public function withdraw(int $amount): void
    {
        if ($amount > $this->balance + $this->limit) { // forgets $this->held
            throw new \DomainException('Not enough money');
        }
        $this->balance -= $amount;
    }

    // deposit(), hold(), release(), available() ...

    #[Invariant]
    public function holdsAreCovered(): bool
    {
        return $this->held >= 0 && $this->available() >= 0;
    }
}
```

```console
$ bin/tla php tests/fixtures/php/Account.php
Invariant violated: Account::holdsAreCovered()
  at tests/fixtures/php/Account.php:59

  1. new Account(limit: 1)  (line 16)
       $balance = 0, $held = 0, $limit = 1
  2. hold(amount: 1) returned true at line 36  (line 30)
       $balance = 0, $held = 1, $limit = 1
  3. withdraw(amount: 1)  (line 40)
       $balance = -1, $held = 1, $limit = 1
```

`--json` prints the same as JSON, `--write directory` saves the `.tla` and `.cfg`
files instead of checking them, `--class Name` chooses a class, `--stuck` also
reports a state where every call throws, and `--workers N` checks in parallel.
Exit codes are those of `tla check`, with two more: 14 when the code itself fails, by an
`Error`, where PHP only warns, or because PHP or the framework refuses it, and 255 for code that cannot be checked at all.

Attributes, in `TlaPhp\Php\Attribute`:

| Attribute | On | Meaning |
| --- | --- | --- |
| `#[Invariant]` | a method that returns `bool` | True in every reachable state, and for all values of its parameters if it has any |
| `#[Constraint]` | a method that returns `bool` | Do not go on from states where it is false; the result then only covers the others |
| `#[Eventually]` | a method that returns `bool` | True at some point of every execution; with `after: 'other'`, whenever `other()` was true |
| `#[Fair]` | a method | Not postponed for ever while it can change the object; `strong: true` also when it only can again and again. It is about the method, and not about each of its arguments |
| `#[Always]` | a method that returns `bool`, with a parameter `self $before` | True of every call that changes the object: `$before` is the object before it, `$this` the one after it |
| `#[Refines('Spec.tla')]` | a method that returns an array | What the object does is what a TLA+ specification allows; see [below](#following-a-specification) |
| `#[View]` | a method | What it returns stands for the object: of two states with the same view only the first is looked at |
| `#[Symmetric]` | an enum | Its cases may change places: states that only differ in which case is which are looked at once |
| `#[Range(min, max)]`, `#[Values(...)]` | a parameter | The arguments to try |
| `#[Ignore('why')]` | a method | Leave it out; the report lists it |

Only those arguments are tried, so a default value that is not among them is not. The report says so. Add it to the values if callers leave the argument out.

Parameters of type `bool`, an enum, or a PHPDoc `int<0, 5>` or `'a'|'b'` need no
attribute. A PHPDoc range or literal type on a property is checked like an invariant.
What a method returns is compared with its `@return` too, when that says more than PHP checks, such as
`list<int>` or `int<0, 5>`. Another value is a warning in the notes, and no error.
Temporal properties are only checked when the search ends without another error;
otherwise the report lists them under "Not checked".

What is translated:

- **Types**: `int`, `bool`, `string`, enums, nullable versions of them, and arrays
  whose PHPDoc is `list<T>` or `array<K, V>`.
- **Statements**: assignments, `if`, `match`, `for`, `while`, `foreach`, `return`,
  `throw`, `unset`, `break` and `continue` of the innermost loop.
- **Expressions**: integer arithmetic, comparisons, `&&`, `||`, `? :` with both results, `??`,
  `isset`, class constants, calls of the class's own methods and of methods of enums.
- **Functions**: `count`, `in_array`, `array_key_exists`, `array_sum`, `array_values`,
  `array_merge`, `array_slice`, `array_reverse`, `array_fill`, `array_is_list`,
  `array_map` and `array_filter` with an arrow function, `array_push`, `array_pop`,
  `array_shift`, `array_unshift`, `range`, `min`, `max`, `abs`, `intdiv`, `is_null`.

A class with anything else, such as objects in properties, inheritance, traits, closures,
floats, `BcMath\Number` or `try`, has no exact translation. TLA-PHP then runs its code in its own
interpreter, calls every public method in every reachable state, and checks the same attributes. The
report names the line that could not be translated. In a class that is run this way:

- **An interface** that nothing in the file implements gets a stand-in: every call to it
  returns any value of its return type, so `ready(): bool` is tried both ways. It never throws.
  The report says so, because an error may need an answer the real object never gives.
- **To choose the answers**, or for return types without a finite set of values, write a class
  in the file that implements the interface. `Model::choose(['a', 'b'])` tries each value, and
  `Model::mayThrow($exception)` tries both ways. `random_int()` over ten values or fewer is tried in full.
- **Untyped parameters**, common in Laravel, take their values from `@param`: `bool`, `'a'|'b'|null`,
  `int<0, 3>`, an enum or a class.
- **A public method without values** for a parameter is an error, and all of them are listed
  together. One that plainly changes nothing is left out instead, and the report lists it.
- **Numbers of BcMath** (`BcMath\Number`, PHP 8.4) are exact, and never become floats. `#[Values('0.10', '2.50')]` and `#[Range(1, 3)]` make such numbers for a
  parameter `Number $amount`; a float there is refused. 1.0 and 1.00 are equal for `==` but are two states, for a later step can tell them apart. When only the amount counts,
  a `#[View]` with `bcadd((string) $this->total, '0', 2)` gives fewer states.
- **Classes of a framework** have stand-ins, described in [Scenarios](scenarios.md). The framework's own code runs instead when it
  is in the project, needs no scenario, and is what is being checked: the class itself, or what it is
  built on. It also does when a stand-in lacks something the code uses. The notes name what ran.
- **Input and output, databases, caches and queues** need a scenario, described in [Scenarios](scenarios.md). The clock stands still.

## Rules about steps

An invariant sees one state. `#[Always]` compares the two sides of a call, so it can say that something never goes back:

<!-- tla: exit 13 -->
```php
<?php
use TlaPhp\Php\Attribute\{Always, Range};

final class Invoice
{
    private int $total = 0;
    private bool $isSent = false;

    public function add(#[Range(1, 2)] int $amount): void
    {
        if ($this->total < 4) {
            $this->total += $amount; // also when it was sent
        }
    }

    public function send(): void
    {
        $this->isSent = true;
    }

    #[Always]
    public function sentInvoicesStayAsTheyAre(self $before): bool
    {
        return !$before->isSent || $this->total === $before->total;
    }
}
```

The last call of the trace is the one that breaks the rule. The exit code is 13.

## Following a specification

When there is a TLA+ specification of what the class should do, `#[Refines]` checks that the class does only that. The method
returns a value for each variable of the specification; the path is relative to the PHP file:

```php
#[Refines('Bank.tla')]
public function asBank(): array
{
    return ['balances' => $this->balances];
}
```

Every call must be a step of the specification, or leave all of these values as they are. Work that takes several calls is so one step of
the specification: the call where its values change. A `Bank.cfg` beside it gives the constants, and the name of the formula in
`SPECIFICATION`; a second argument, `#[Refines('Bank.tla', 'FairSpec')]`, names another one. An array becomes a tuple when it is a list,
and a function of its keys otherwise. An enum becomes the name of its case, and null a model value `null`, which the specification can
have as `CONSTANT null`.

## Fewer states

- **`#[View]`** is for objects that also keep what does not matter, such as a log. Leave out only what no check and no `if` depends on: a state
  that is taken for another is never looked at. Checks still see the whole object.
- **`#[Symmetric]`** is for an enum of users, servers or other things that are all alike. With three cases there are up to six times fewer states.
  It is your promise that no code singles out a case or depends on the order of an array by case. The report warns when the code names
  one. A text made of a case, such as `"user:{$id->value}"`, does not take part, and the report says so.
- Neither goes with `#[Eventually]` or `#[Refines]`, which are about whole executions and need every state.

## Functions without a class

A file of functions is checked as if they were the methods of one object: its state is the global variables of the file and the static variables of
the functions. `tla php` runs the code outside of the functions first, and then calls them in every order.

<!-- tla: exit 12 -->
```php
<?php
use TlaPhp\Php\Attribute\{Invariant, Range};

/** @return list<int> */
function split(int $total, int $parts): array
{
    return array_fill(0, $parts, intdiv($total, $parts)); // forgets the rest
}

#[Invariant]
function losesNothing(#[Range(0, 5)] int $total, #[Range(1, 3)] int $parts): bool
{
    return array_sum(split($total, $parts)) === $total;
}
```

```text
Invariant violated: losesNothing(1, 2)
```

- An `#[Invariant]` with parameters is asked for all of their values, here and in a class.
- Functions whose parameters have no values are only called by the others, when there is an `#[Invariant]`. The report lists them.
- `#[Always]` gets an array with the global variables as they were before the call.
- When the file has classes too, it is the functions that are checked if one of them has an attribute, and the class otherwise. `--class` chooses a class.

## Classes that you cannot edit

To check a class you cannot edit, such as one of a package, extend it and say what to try:

```php
final class MarkingCheck extends \Symfony\Component\Workflow\Marking
{
    public function mark(#[Values('a', 'b')] string $place, #[Range(1, 2)] int $nbToken = 1): void
    {
        parent::mark($place, $nbToken);
    }

    // ... the other methods that take arguments, and the invariants
}
```

## What to know about the model

- A call that throws keeps the changes made before the exception, as in PHP.
- An exception is one of the answers of a method. An `Error`, such as `TypeError` or
  `DivisionByZeroError`, is a bug, and is reported with the calls that lead to it. If a method
  throws one on purpose, say so with `@throws`. After `@throws void`, any exception is a bug.
- When a method threw in every call, nothing is known about its work. The report then
  starts with a warning that names it, and not with "No error found". The exit code is still 0.
- Where PHP only warns and goes on with null, such as an undefined array key, the
  check stops and says so. It also stops when null is used as a number, when a list
  would get a gap, and in a loop that has not ended after 1000 iterations.
- `__invoke()` is called like any public method. `__call()` is not, as the names it answers to
  are not known; the report lists it.
- A `WeakMap` keeps its entries here, as nothing says when an object is gone. So `count()` of one is refused.
- A translation does not keep the order of the keys of an `array<K, V>`, so code whose
  result depends on it is refused.
- Integers of a translation have 32 bits, as in TLC; leaving them is an error, not an overflow.
- `--max-states` counts the states inside the `#[Constraint]`. Those just outside of it are checked too,
  and may be five times as many before the search gives up.
- A class whose numbers or arrays grow without end needs a `#[Constraint]`. `tla php` warns
  before the search when it finds one that does. A search that fills the memory ends with
  exit code 2 and says what grows; `--memory 8G` gives it more than the usual 4 GB.
- The result holds for the arguments that were tried, for calls that run one at a
  time, and for changes made through the class's methods.
- Any public method is called at any time, and a real caller may not do that. Before you
  call a counterexample a bug, look at who calls the method and what they check first.
