# Command line

```text
tla doctor [DIR] [--all] [--json]
tla routes [TEXT] [--project DIR] [--all] [--json]
tla new 'POST /coupons/{code}/redeem' [--project DIR] [--output FILE | --stdout]
tla new 'App\Service\Checkout::pay' [--project DIR] [--output FILE | --stdout]
tla tests [PATH] [--filter TEXT] [--all] [options]
tla skill [DIR] [--force] [--stdout]
tla docs [page]
tla php <File.php | directory> [options]
tla check Spec.tla [options]
tla prove Spec.tla [options]
tla parse <Spec.tla | Model.cfg>...
tla eval '<expression>'
tla eval Spec.tla [Model.cfg] '<expression>'
```

## tla doctor

Says what `tla php` makes of an application: its framework, database and tables, what every scenario in it will note, and which methods to look at first.
`DIR` is the directory with the `composer.json`, the current one unless you say so. `--project DIR` works too. Five methods are shown, `--all` shows the rest, and `--json` prints all of it as data.

The methods come from reading the code. For each one it says why:

| It says | It saw |
| --- | --- |
| decides by what it read and then writes without a lock | An `if` on a row, and a write after it. An `UPDATE` with a condition, whose number of rows is looked at, is as good as a lock |
| decides by what it read before it takes the lock | An `if` on a row that was read earlier, and nothing under the lock asks the same again |
| takes a lock inside the transaction | `Cache::lock()` or `createLock()` in a transaction: it is free again before the commit |
| locks, and still uses the object that it was given | A model that the caller read before the lock, and that is not read again |
| writes what it computed from what it read | `$x->total += ...` and a save |
| dispatch() is inside a transaction | A job that a worker may take before the commit |
| calls another system before the write | An HTTP client or an SDK, and then a write that a crash may prevent |
| writes N times outside of one transaction | Two commits, with a crash in between |
| is a job that writes: a queue may deliver it twice | A handler or a job |

For Symfony, the line `Container` says whether requests can be checked, which need the container that Symfony builds, and how to build it.

Exit codes: 0, also when there are hints, 255 when no scenario can run in the project, 1 for a wrong command line.

## tla routes

Lists what an application answers to, as its own router says, with those first where two requests at the same time may matter. The reasons are those of `tla doctor`: guesses from
the code. `TEXT` shows only routes with that text in their path or code, `--all` also those that only read, and `--json` prints data. The packages of the application have to be installed.
See [Checking a route](routes.md).

Exit codes: 0, or 255 when the application does not start.

## tla new

For a **route**, `tla new 'POST /coupons/{code}/redeem'` writes a scenario that sends the request twice at the same time. It sends it once itself, and says what it answers and which tables it changed.
The method may be left out, and a path with values, such as `/coupons/ABC/redeem`, finds its route too.

For a **method**:


Writes a first scenario for a method into `scenarios/`: the rows, the services, a request or a DTO, the user who is logged in, fakes for interfaces and HTTP clients,
and the options that its hints ask for. It never overwrites a file. The method may be a controller action, a service, a job, a message handler, a command or a
processor of API Platform. A short name will do when only one class has it: `tla new 'Checkout::pay'`.

`holds()` returns false until you write the property, so the first run shows what the processes do.

`--project DIR` names another project, `--output FILE` another file, and `--stdout` prints it.

## tla tests

Reads the feature tests of a Laravel application, and runs each one up to a request that changes something (`POST`, `PUT`, `PATCH` or `DELETE`). That request is then sent twice at the
same time, in every order, and two must end [as if one came after the other](scenarios.md#without-a-rule). [From the tests you have](routes.md#from-the-tests-you-have) shows it.
`PATH` is a test or a directory of them.

| Option | What it does |
| --- | --- |
| `--filter TEXT` | Only tests with that text in `Class::method` |
| `--all` | Every test. Otherwise `POST /orders/7/pay` is not tried again when another test sent `POST /orders/3/pay` |
| `--isolation LEVEL`, `--database mysql\|postgres` | As for `tla php` |
| `--max-states N`, `--max-seconds N` | For each request: 20000 and 60. The orders with the fewest switches from one request to the other come first |
| `--memory SIZE` | For all of it: `4G` |
| `--project DIR`, `--json` | Another project, and data instead of text |

| It says | It means |
| --- | --- |
| `LOOK` | Two at once ended as they never do one after the other. The lines below it say what is different, and then come the steps |
| `ok` | Every order was tried, and all of them end like that |
| `partly` | There was no time for every order. It says with how many switches from one request to the other all of them were tried |
| `refused` | The application answered 400 or more every time, so nothing was checked |
| `not run` | Something is not modelled, or the test failed before its request |

Exit codes: 0, also when there is something to look at, since only you know whether it is wrong. 255 when the application does not start or nothing could be run, 1 for a wrong command line.

## tla skill

Copies the [skill for coding agents](agents.md) into `DIR/.claude/skills/tla-php`. It does not replace one that was changed, unless you say `--force`. `--stdout` prints it, for
agents that read another file.

## tla docs

Lists the pages of this manual, and `tla docs common-bugs` prints one, as it is in the version you have. `tla docs symfony` works as well.

## tla php

Runs the classes with `#[Scenario]` in a file or a directory. A class without one is [checked by itself](classes.md).

| Option | Meaning |
| --- | --- |
| `--class Name` | Only this class |
| `--project DIR` | The application, when the scenario is not inside of it |
| `--database mysql\|postgres` | Instead of what the configuration says |
| `--isolation LEVEL` | `read-committed`, `repeatable-read` or `serializable`. Without it, the default of the database |
| `--crashes N` | Processes that may die between two steps |
| `--redeliveries N` | Jobs that may be delivered twice |
| `--failures N` | Calls to other systems (HTTP, mail, a queue) that may fail, before or after these did their work |
| `--serial` | Every order has to end [as if one process came after the other](scenarios.md#without-a-rule), also when the scenario has rules |
| `--max-states N` | Ends the search after N states: 200,000 |
| `--max-seconds N` | Ends each search after N seconds, with exit code 2 |
| `--memory 8G` | Instead of 4 GB. A container that has less is held to what it has |
| `--json` | Prints data: see below |

For a class without a scenario: `--write DIR` saves the TLA+ specification instead of checking it, `--stuck` also reports a state where every call throws, and
`--workers N` or `auto` checks in parallel.

### Exit codes

| Code | Meaning |
| --- | --- |
| 0 | No error found |
| 1 | The command line is wrong |
| 2 | The search was cut short, by `--max-states`, `--max-seconds` or the memory. Nothing was found in what was searched |
| 11 | Processes that wait for ever |
| 12 | An `#[Invariant]` or `#[AtEnd]` is false |
| 13 | An `#[Eventually]` is never true in some run; in a class, also a step that `#[Always]` or `#[Refines]` does not allow |
| 14 | An `Error` or a warning of PHP in a process, or code that PHP or the framework refuses |
| 150 | The file does not parse |
| 255 | Something is not modelled. The message has the file and the line |

With several scenarios, the code is that of the first one that is not 0.

### GitHub

`--github` prints the report and, after it, the commands that make GitHub Actions show the problem beside the line it is about. It also adds
the report to the summary of the job. The [GitHub Action](ci.md) uses it.

### JSON

`--json` prints one object with `exitCode` and `scenarios`. A program in PHP gets the same [as an object](api.md). Each scenario has:

| Key | Content |
| --- | --- |
| `status`, `exitCode` | `ok`, `violation`, `incomplete` ... and the code from above |
| `problem` | `message`, `file` and `line` of the property that is false |
| `trace` | The steps: `process`, `what`, `result`, `file`, `line`, `changes` |
| `neverFinished` | Processes that threw in every order |
| `differences` | For two that got in each other's way: what is only in this ending (`here`), and only in the one that is most like it when one comes after the other (`there`) |
| `nothingChanged` | `true` when no process changed anything, so that only the start was looked at |
| `alwaysRefused` | Processes whose requests were answered with 400 or more in every order: `status`, `request` and `why`. They checked nothing |
| `notes` | What was assumed |
| `states` | How many were visited |

## tla check

Checks a [specification](tla-plus.md). The options are those of TLC, with one hyphen or two. The exit codes are [those of TLC](tla-plus.md) too.

| Option | Meaning |
| --- | --- |
| `-config FILE` | The configuration, instead of the `.cfg` with the name of the specification |
| `-deadlock` | Turns off the search for deadlocks |
| `-workers N`, `-workers auto` | N processes, or one for each core, with the same result as one |
| `-memory 8G` | Instead of 4 GB |
| `-seed N` | Repeats the random choices of a run |
| `-simulate num=N`, `-generate num=N`, `-depth D` | N random behaviors of D steps instead of every state |
| `-dfid N` | Searches depth first, a level more each time, for behaviors of at most N states. One worker, no temporal properties |
| `-coverage MINUTES` | Counts how often each action happened and each expression was evaluated. Prints it at the end, and every so many minutes |
| `-continue` | Goes on after an invariant is violated, and prints each violation |
| `-inv EXPRESSION` | One more invariant. It can be repeated |
| `-invlevel N` | Stops, with a trace, at the first behavior of N states |
| `-postCondition Module!Operator` | One more postcondition, of a module that need not be part of the specification. It can be repeated |
| `-lncheck default\|final\|off` | `off` leaves out temporal properties. The other two are the same here: they are checked at the end |
| `-maxSetSize N` | The most elements of a set that is enumerated: 1,000,000 |
| `-checkpoint MINUTES` | Saves the search every so many minutes. 0, or no option, never saves it |
| `-recover DIRECTORY` | Goes on from a checkpoint |
| `-metadir DIRECTORY` | Where checkpoints go, instead of `states/` beside the specification |
| `-difftrace` | Shows only the variables that changed in each state of a trace |
| `-view` | Shows the value of `VIEW` in a trace instead of the variables |
| `-terse` | Does not enumerate sets such as `SUBSET S` to print them |
| `-nowarning` | Prints no warnings |
| `-tool` | Puts TLC's codes around each message, for editors that read them |
| `-userFile FILE` | Writes there what the specification prints |
| `-dump FILE` | Writes every state to `FILE.dump` |
| `-dump dot[,OPTIONS] FILE` | Writes the state graph to `FILE.dot`, for GraphViz. Options: `colorize`, `actionlabels`, `snapshot`, `constrained`, `stuttering`, `strict` |
| `-dumpTrace json\|tla FILE` | Writes the counterexample to a file. It can be repeated |
| `-generateSpecTE` | Writes `Spec_TTrace_TIME.tla`, a [specification with only the counterexample](tla-plus.md#looking-at-a-counterexample) |
| `-teSpecOutDir DIRECTORY` | Where to write it, instead of beside the specification |
| `-loadTrace json FILE` | Follows a trace that `-dumpTrace json` wrote, instead of every state |

`-cleanup`, `-gzip`, `-modelcheck`, `-fp N`, `-fpbits N`, `-fpmem N`, `-noTE`, `-noTEBin`, `-noGenerateSpecTE` and `-noGenerateSpecTEBin` are accepted and change nothing.
An option that is not known is an error.

## tla prove, parse and eval

[Proofs](proofs.md) and [Specifications](tla-plus.md) have their options.
`tla prove` exits with 0 when everything is proved, 3 when something is not or has no proof, 1 for an option that is wrong, and 150 or 151 when it cannot read the module.
