# Roadmap

TLA-PHP is built in three parts. Each milestone is checked against the reference
tools (TLC from `tlaplus/tlaplus`, TLAPM from `tlaplus/tlapm`) before it is called done.

## Part 1: TLC in PHP

1. **Parser** (done; proofs are skipped as TLC skips them): TLA+ modules and expressions with SANY's precedence
   rules and bulleted `/\` `\/` lists, plus TLC `.cfg` files. `tla parse`.
2. **Values and evaluator** (done): integers,
   strings, booleans, sets, functions, tuples, records, model values;
   `Naturals`, `Integers`, `Sequences`, `FiniteSets`, `TLC`, `Bags`; `'`,
   `UNCHANGED`. TLC's 32-bit integer overflow error. `tla eval`.
3. **Safety checker** (done): initial states, successors, fingerprints,
   breadth-first search, invariants, action properties, constraints, `VIEW`,
   `SYMMETRY`, deadlock, `ENABLED`, TLC-style traces and exit codes. `tla check`.
4. **Conformance** (done): `scripts/compare-with-tlc.php` runs models, and random
   changes of them, through `tla2tools.jar` and TLA-PHP and compares the exit
   code, the counts and the kind of error; CI does it on every push.
   `scripts/check-corpus.php` compares with the results that `tlaplus/Examples`
   records. Names, arity and precedence follow SANY, checked against it. Left out:
   SANY's levels before evaluation.
5. **Performance** (done): `bin/tla` drops Xdebug and turns on the
   JIT; `-workers N` forks workers whose results are merged in queue order, so
   any number of workers gives the result of one; expressions and actions are
   compiled to closures; visited states are 64-bit fingerprints in packed strings,
   about 25 bytes each.
6. **Liveness** (done): temporal properties under weak and strong fairness, by
   looking for a fair cycle in the product of the state graph with a tableau of
   the negated property. Checked against a direct reading of the semantics on
   random graphs (`tests/Check/LivenessTest.php`) and against TLC 1.8.0.
7. **The rest of TLC** (done): nested modules, `LOCAL`, the community modules, the
   Randomization module, `ALIAS`, `POSTCONDITION`, simulation, coverage
   statistics, checkpoints, trace exploration specifications and the other options
   of TLC's command line. Left out: the debugger, and running programs with `IOExec`.

## Part 2: TLAPM in PHP

1. **Proofs** (done): the whole proof language is read, with step names, `USE`,
   `HIDE`, `PICK`, `SUFFICES`, `TAKE`, `WITNESS`, `CASE` and `DEFINE`.
2. **Obligations** (done): what each step may use, level by level, with
   definitions opaque until a proof cites them. `tla prove`.
3. **A prover in PHP** (done): congruence closure, a tableau with backjumping,
   restarts and learned clauses, instantiation by patterns, integer arithmetic with
   some products of variables, sets, functions and sequences, and a decision
   procedure for propositional temporal logic, with fairness for every process. It
   never needs a program outside PHP. `scripts/check-proofs.php` measures it on the
   proofs of `tlaplus/Examples` (6,806 of 6,877 obligations), and
   `scripts/fuzz-prover.php` looks for anything false that it proves.
4. **Options of TLAPM** (done): `--line`, `--method`, `--stretch`, `--summary` and a
   cache of what was proved.
5. **An SMT solver as a second opinion** (`--solver`, first version): only when the
   user gives its command. Not tried yet with a real solver.
6. **Next**: the 71 obligations of `tlaplus/Examples` that are left, most of them long
   case analyses that run out of time; more nonlinear arithmetic; and a certificate
   for each proof that a small separate checker can read.

## Part 3: PHP to TLA+

Model checking PHP code: classes as state, public methods as actions, boolean
methods as invariants, attributes (`#[Eventually]`, `#[Fair]`, ...) for temporal
properties, input domains from PHP types and PHPDoc.

1. **One class** (first version done): `tla php` translates a class with scalar,
   enum and array properties, checks it, and shows violations as PHP calls.
   Anything without an exact translation is refused with its file and line.
   `tests/Php/FidelityTest.php` runs the real objects of the fixtures through
   every reachable state and compares them with the model. Next: the trace as
   data from the checker, instead of reading its printed report.
2. **More PHP** (first version done): a class without an exact translation is run in
   an interpreter, in every order of calls. `tests/Php/ObjectCheckerTest.php` compares both ways on the
   classes that have a translation. Interfaces are answered by stand-ins that return any
   value of a finite type. Next, by how often 73 classes of Laravel and Symfony needed
   it: values for `string`, `array` and untyped parameters without writing a subclass; stand-ins
   that throw, and that answer `string` and `int`; a clock that moves in an ordinary class;
   exact translations for objects as properties, inheritance and `try`, and for
   arrays without PHPDoc, so that these reach TLA+ and its proofs too.
3. **Several objects and concurrent calls** (first version done): `#[Scenario]` runs
   the application's own code in every order of its database, cache and queue
   steps, with stand-ins for Laravel, Symfony, CodeIgniter 4, CakePHP 5, Laminas,
   Slim 4, Yii 2 and Yii 3. See [docs/scenarios.md](docs/scenarios.md).
4. **Comparison with the real thing** (done): `scripts/compare-with-mysql.php` runs random
   statements of two processes on MySQL and on the simulated database;
   `scripts/run-on-laravel.php` runs scenarios on Laravel itself, with a process each, and
   compares what happens with what `tla php` says. The stand-ins of all eight
   frameworks were compared with the running frameworks. PostgreSQL has a model of its own,
   compared by `scripts/compare-with-postgres.php`. Next: lock timeouts, and partial-order reduction for larger scenarios.
5. **Whole applications** (first version done): `App` sends requests, commands and jobs through the real code of `vendor/`, for all frameworks above, API Platform, Mezzio and
   pages without a framework, with models only at the borders. `tla routes` and `tla new 'POST /path'` start from the application's own router. See [docs/routes.md](docs/routes.md).
   Next: uploads, services of the application's container as parameters of a process, and fewer orders to try in large applications.
6. **First use** (done): a manual whose examples are tests, `tla doctor`, `tla new`, `tla docs`, and a skill for coding agents.
   Next: a package on Packagist, routes of Laravel in `route()`, window functions and `UNION`, named queues.
