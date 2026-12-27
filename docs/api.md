# Using it from PHP

An editor, a bot, a dashboard or a test framework can run TLA-PHP and get the report as an object, without reading what the command line prints. This needs version 0.1.1 or later.

<!-- api -->
```php
use TlaPhp\Tla;

require 'vendor/autoload.php';

$report = Tla::checkPhp('scenarios/Transfer.php');

if ($report->isSuccess()) {
    echo "Every order was tried, and the rules hold.\n";
} else {
    $failure = $report->getFailure();
    echo "{$failure->name}: {$failure->verdict->value}\n";
    foreach ($failure->problems as $problem) {
        echo "{$problem->message} (line {$problem->line})\n";
    }
    foreach ($failure->steps as $number => $step) {
        echo $number + 1, ". {$step->process}, line {$step->line}: ", implode(', ', $step->changes) ?: 'nothing changed', "\n";
    }
}
```

```text
Plain\Transfer: violated
Invariant violated: Transfer::noMoneyAppears() (line 50)
1. withdraw #1, line 21: nothing changed
2. withdraw #1, line 27: nothing changed
3. withdraw #2, line 21: nothing changed
4. withdraw #1, line 28: accounts 1: balance 100 -> 40, cash: + 60
5. withdraw #2, line 27: nothing changed
6. withdraw #2, line 28: cash: + 60
```

There are two calls:

| Call | Does what |
| --- | --- |
| `Tla::checkPhp($path, $options, $onProgress)` | [`tla php`](cli.md#tla-php) does: the scenarios of a file or a directory, one class, or a file of functions |
| `Tla::checkSpecification($path, $options, $onProgress)` | [`tla check`](cli.md#tla-check) does: a specification in TLA+ |

Both print nothing, never end the program, and return a `Report`. `$onProgress` is a closure that receives a line of text now and then while a search is long. A search
stops when that closure throws, and the exception goes through to your code.

## Options

They are those of the command line, as named arguments. New ones may come in any place, so always write the names.

<!-- api -->
```php
use TlaPhp\Api\PhpOptions;
use TlaPhp\Tla;

require 'vendor/autoload.php';

$report = Tla::checkPhp('scenarios', new PhpOptions(database: 'postgres', isolation: 'serializable', crashes: 1, maxSeconds: 60));
foreach ($report->results as $result) {
    echo "{$result->name}: {$result->verdict->value}, {$result->states} states\n";
}
```

```text
Plain\Transfer: no-error-found, 34 states
```

`PhpOptions` has `class`, `project`, `database`, `isolation`, `crashes`, `redeliveries`, `serial`, `maxStates`, `maxSeconds`, `memory`, `stuck`, `workers` and `failures`.

`SpecificationOptions` has `config`, `deadlock`, `workers`, `seed`, `simulate`, `depth`, `maxDepth` (`-dfid`), `invariants` (`-inv`), `liveness` (`-lncheck`), `maxSetSize` and `memory`. The options
that print more or write files, such as `-dump` and `-coverage`, are only on the command line.

## The verdict

**Ask `isSuccess()`, or compare with `Verdict::NoErrorFound`. Everything else is not a success.** Do not list the verdicts that are failures: a new one may come, and your list would let it pass.
The exit code is not enough either, since 0 also stands for a warning.

| `Verdict` | Exit code | Meaning |
| --- | --- | --- |
| `NoErrorFound` | 0 | Every state was looked at, there was something to check, and there is no warning |
| `Warned` | 0 | Nothing was found, and `warnings` says why that means little: there is no rule, a method threw every time, a request was always refused, something is not in the model |
| `Violated` | 10, 12, 13 | A rule is false |
| `Stuck` | 11 | Processes that wait for ever, a deadlock, or with `stuck` an object that no call can change |
| `Failed` | 14 | The code fails by itself, with an `Error` or a warning of PHP |
| `Incomplete` | 2, or 0 for a specification | A limit ended the search, or it never looks at every state, as with `simulate`. Nothing was found so far, which proves nothing |
| `NotChecked` | all others | Nothing was checked: the file is not there or does not parse, or something is not modelled |

So these can never look like a success:

- **Nothing was checked.** A directory without scenarios is an exception, a report always has at least one result, and a class without rules is `Warned`.
- **A limit** of states, seconds or memory is `Incomplete`.
- **A warning**, which the command line prints and still ends with 0, is `Warned`.
- **One of several scenarios** that is not a success makes the whole report not a success.

`NoErrorFound` is not a proof that the application is right. It speaks of the processes, the rows and the rules of the scenario: see [how far to trust it](accuracy.md).

<!-- api -->
```php
use TlaPhp\Api\Verdict;
use TlaPhp\Tla;

require 'vendor/autoload.php';

file_put_contents('Counter.php', '<?php final class Counter { private int $count = 0; public function reset(): void { $this->count = 1; } }');
$report = Tla::checkPhp('Counter.php');

var_dump($report->exitCode, $report->isSuccess(), $report->verdict === Verdict::Warned);
echo $report->results[0]->warnings[0], "\n";
```

```text
int(0)
bool(false)
bool(true)
There is no rule to check: only errors of PHP were looked for
```

## The report

A `Report` is about the whole call:

| | |
| --- | --- |
| `results` | A `Result` for each scenario, or one for a class or a specification. It is never empty |
| `verdict`, `exitCode` | Those of the first result with an exit code other than 0; else of the first with a warning |
| `isSuccess()` | Whether all results are a success |
| `getFailure()` | The first result that is not a success, or null |
| `text` | What the command line prints for people |
| `toArray()`, `toJson()` | What the command line prints with `--json`; `json_encode($report)` works as well |

A `Result` is about one scenario, class or specification:

| | |
| --- | --- |
| `name` | The scenario, the class or the module; the file when it could not be read |
| `verdict`, `exitCode` | Its own |
| `problems` | What is wrong: `message`, `file` and `line`. The last two are null when it is not about a line |
| `steps` | The counterexample, from the start to the step that breaks something. Empty when there is none |
| `backToStep` | For a run that never ends: the step, counted from 1, where it goes on after the last one. Else null |
| `warnings` | Why finding nothing says little |
| `notes` | What was assumed |
| `states`, `tried` | How many different states were found, and how many steps were tried |
| `text`, `toArray()` | As above, for this one |

A `Step` has `process` (null for a class and a specification), `action` (what it did), `result` (what came back, or null), `file`, `line`, and `changes`: a text for each value that is another
one after it.

The texts are for people, and may be written in another way in the next version. Decide with `verdict`, never by looking for words in `text` or `message`.

### JSON

For `checkPhp()`, `toJson()` gives the bytes that [`--json`](cli.md#json) prints. `tla check` has no `--json`, so a specification has keys of its own: `status` (the value of the verdict), `exitCode`, `specification`,
`file`, `problems`, `trace` (each with `action`, `file`, `line`, `changes` and all the `variables`), `backToStep`, `warnings`, `checked` (the rules), `seed`, and `states` with `distinct`, `generated` and `depth`.

<!-- api -->
```php
use TlaPhp\Api\SpecificationOptions;
use TlaPhp\Tla;

require 'vendor/autoload.php';

$report = Tla::checkSpecification('specs/DieHard.tla', new SpecificationOptions(seed: 1, workers: 2));
$data = $report->toArray();

echo $data['status'], ' after ', count($data['trace']), " states\n";
echo json_encode(end($data['trace'])), "\n";
```

```text
violated after 7 states
{"action":"BigToSmall","file":"specs\/DieHard.tla","line":14,"changes":["big: 5 -> 4","small: 2 -> 3"],"variables":{"big":"4","small":"3"}}
```

## Errors

There are two kinds, and they never mix:

- **The call is wrong**: an option with a value that it cannot have, an option of scenarios for a class, a directory without scenarios. That is the exception `TlaPhp\Api\InvalidOptions`, which the command line ends
  with 1 for. Nothing was checked.
- **Something is wrong with what is checked**, or it cannot be checked, also when the file is not there. That is never an exception: it is in the report, as a verdict with `problems`.

Any other exception is a bug of TLA-PHP, or comes from your own `$onProgress`. Do not take it for a result.

<!-- api -->
```php
use TlaPhp\Api\InvalidOptions;
use TlaPhp\Api\PhpOptions;
use TlaPhp\Tla;

require 'vendor/autoload.php';

try {
    Tla::checkPhp('src/Account.php', new PhpOptions(crashes: 1));
} catch (InvalidOptions $error) {
    echo $error->getMessage(), "\n";
}
echo Tla::checkPhp('src/Missing.php')->verdict->value, "\n";
```

```text
--crashes is for scenarios, and there is no class with #[Scenario] in src/Account.php.
not-checked
```

## Inside your program

The code that is checked is read and interpreted. It is never loaded, so its classes and functions do not exist in your program, and your own constants and functions do not exist for it.

A check gives the same answer whatever your program did before, and leaves nothing behind:

- The error level and handler, `precision` and the like, the time zone, the locale and the encoding of `mbstring` are those that PHP was started with during a check, and yours again after it. Your `$onProgress`
  runs with yours.
- The working directory, autoloaders, signal handlers, output buffers and random numbers are not touched.
- Checks may follow each other in one process, and one may start in the middle of another, for example in an autoloader.

What to know:

- **Memory**: the limit is 4 GB during a check, or what `memory` says, and yours again at the end. `null` keeps yours. A search ends as `Incomplete` before it is full. A class with an
  [exact translation](classes.md) and a specification do not look at the limit, so there PHP may end the program with a fatal error.
- **Time**: `maxSeconds` is for each scenario, and for each class. In a class with an [exact translation](classes.md) it ends the search for states, not the look at temporal properties that follows. The `max_execution_time` of PHP, which is 0 on the command line, still ends a program.
- **Workers** are forks of your process. They run none of your code, also not your shutdown functions. Without the extensions pcntl and posix one process does all, with the same result.
- **Files**: what was read of packages is kept in `~/.cache/tla-php`, or in `$XDG_CACHE_HOME`. Set the variable `TLA_PHP_NO_CACHE` in the environment to turn that off.
- **Xdebug** makes it many times slower. The command line turns it off by itself, and here you do, with `XDEBUG_MODE=off`.

A web server or an editor does better to start a process of its own for this. A long search would hold up the request, and a fatal error ends only that process.

## In tests

With PHPUnit, the trait [`ChecksEveryOrder`](ci.md#phpunit) does this in one line. For another framework, compare with one verdict and show the text:

```php
$report = Tla::checkPhp(__DIR__ . '/../scenarios/BuyScenario.php');
expect($report->isSuccess())->toBeTrue($report->text);
```

This is stricter than the trait, which goes by the exit code and so lets a warning pass.

## What is stable

Public, and marked with `@api`:

- `TlaPhp\Tla`, and all in `TlaPhp\Api`

Public as well, since scenarios and tests are written with them, as far as this manual shows them:

- the attributes in `TlaPhp\Php\Attribute`
- the classes that [scenarios](scenarios.md) use: `App`, `Answer`, `Model`, `Output` and `Rows` in `TlaPhp\Php`
- `TlaPhp\PHPUnit\ChecksEveryOrder`

**All other classes are internal**, also when they are not marked, and so is what has `@internal`, such as the constructors of `Report`, `Result`, `Step` and `Problem`. They change without notice.

While the version is 0.x:

- A version 0.x.**y** does not break what is public. It may add: an option, a property, a verdict, a key in the data.
- A version 0.**x** may break it. The [changelog](../CHANGELOG.md) then says what to change.
- What a check finds is not part of the promise. A new version may model more, and find something in code that did not change, or end with another verdict.

Composer reads `^0.1` in the same way: it takes 0.1.5 and not 0.2.0. A program that has to work with later versions as well treats a verdict that it does not know as a failure, and ignores keys that it does not know.
