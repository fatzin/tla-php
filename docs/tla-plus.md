# Specifications

`tla check` reads a TLA+ specification and visits every state of its model, as TLC does.

```bash
tla check DieHard.tla
tla eval '{x * x : x \in 1..5}'
tla eval Main.tla 'Quad(N)'
tla parse Counter.tla
```

`tla check` reads `Spec.cfg` beside the specification, unless `-config` names another file.

| Option | Meaning |
| --- | --- |
| `-deadlock` | Turns off the search for deadlocks, as in TLC |
| `-workers N`, `-workers auto` | N processes, or one for each core, with the same result as one |
| `-simulate num=N -depth D` | N random behaviors of D steps instead of every state |
| `-seed N` | Repeats the random choices of a run |
| `-memory 8G` | Instead of 4 GB |
| `-coverage 1` | Says [how often each action happened](#coverage) |
| `-checkpoint 10`, `-recover DIRECTORY` | Saves the search every 10 minutes, and [goes on from there](#checkpoints) |

The [command line](cli.md#tla-check) has all of them: `-continue`, `-difftrace`, `-dump`, `-dumpTrace`, `-inv`, `-dfid`, `-tool` and others of TLC.

`tla eval` evaluates an expression, either on its own, with every standard module loaded, or in the scope of a module, with the constants of its `.cfg` file and its ASSUMEs
checked first. `tla parse` prints the syntax tree.

Exit codes follow TLC: 0 success, 1 bad command line, 10 an ASSUME or POSTCONDITION that is false or cannot be evaluated, 11 a deadlock, 12 a violated invariant (or a
temporal property that a finite behavior violates), 13 a violated action or temporal property, 14 a failed `Assert`, 75 an evaluation error, 76 an invariant
that cannot be evaluated after an initial state, 150 a module that does not parse, 151 a configuration error, 255 any other error.

## Coverage

A model where an action never happens checks nothing about it. `-coverage 1` counts how often each action happened and prints it as TLC does, every minute and at the end:

```text
<Count line 10, col 1 to line 10, col 5 of module Lights>: 4:6
  line 11, col 6 to line 11, col 14 of module Lights: 6
<Reset line 14, col 1 to line 14, col 5 of module Lights>: 0:0
  line 15, col 6 to line 15, col 14 of module Lights: 6
  line 16, col 6 to line 16, col 15 of module Lights: 0
Warning: The action <Reset line 14, col 1 to line 14, col 5 of module Lights> never happened.
This was never true when it was evaluated: line 15, col 6 to line 15, col 14 of module Lights.
```

`Count` gave 6 states, 4 of them new. The lines below an action say how often each expression in it was evaluated; when all the parts of an expression were evaluated equally
often, one line stands for them. The warning comes last, and names the condition that stops the action. It is not in TLC. The numbers are the same with any number of workers.
A check with `-coverage` takes about twice as long.

## Checkpoints

```bash
tla check Big.tla -workers 8 -checkpoint 10
tla check Big.tla -workers 8 -recover states/26-12-22-10-30-00-4242
```

The first command saves the search every 10 minutes and prints the directory. The second goes on from what was saved last, and ends with the result, the counts and the trace of a run
that was not stopped. The number of workers and the options about what is printed may be others. The specification, its modules, the configuration, the version of TLA-PHP and
the options that change what is found may not: then it says what is different and does not start. Add `-checkpoint` to the second command to go on saving.

A checkpoint is written to another file first, so the one before is good until the new one is whole. It is deleted when a check ends without errors. It holds
data only, but, like a cache, it belongs to who runs the check: do not recover one that you were sent.

## Looking at a counterexample

`-generateSpecTE` writes a specification whose only behavior is the counterexample, to ask more of it. Add expressions to `expression`, at the marked place, and check it:

```bash
tla check Spec.tla -generateSpecTE
tla check Spec_TTrace_1797945295.tla
```

It is one file with its modules and its configuration. TLC reads it too: `java tlc2.TLC -config Spec_TTrace_1797945295.tla Spec_TTrace_1797945295.tla`.

After a change in the specification, `-loadTrace json FILE` says whether the same trace is still possible, without a search of every state. `-dumpTrace json FILE` writes that file.

## The parser

- Modules, `EXTENDS`, `CONSTANTS` (with operator arities), `VARIABLES`, `ASSUME`,
  `THEOREM` statements, `LOCAL`, `RECURSIVE`, `INSTANCE ... WITH`, named instances.
- Operator, function, infix, prefix and postfix definitions.
- The whole expression language: quantifiers, `CHOOSE`, sets, functions, records,
  `EXCEPT`, tuples, `\X`, `IF`, `CASE`, `LET`, `LAMBDA`, labels, `M!Op` and
  positional selectors, actions (`[A]_v`, `<<A>>_v`), fairness, temporal operators.
- SANY's precedence ranges: `a /\ b \/ c` and `2 * -3` are errors, as in SANY.
- Bulleted `/\` and `\/` lists, by column.
- TLC `.cfg` files.
- Nested modules, and names of subexpressions such as `Inv!2!(p)!1`.
- Proofs, which every command but `tla prove` skips.

Before anything is evaluated, names are checked with SANY's rules: each is
defined above its first use or announced with `RECURSIVE`, none is defined twice
(not even by a bound variable), and operators get as many arguments as they have
parameters. SANY also checks levels, such as a primed variable in an ASSUME;
TLA-PHP reports those when it evaluates them.

On the [tlaplus/Examples](https://github.com/tlaplus/Examples) corpus, the parser
reads all 430 modules, with and without their proofs, and all 242 `.cfg` files. To run that check:

```bash
git clone --depth 1 https://github.com/tlaplus/Examples.git corpus/examples
php scripts/parse-corpus.php corpus/examples
```

## The evaluator

- TLC's values: 32-bit integers (overflow is an error), strings, booleans, model
  values (typed and untyped), sets, functions, tuples, records. A function over
  `1..n` is a tuple and one over strings is a record, as in TLC.
- TLC's comparison rules: `1 = "a"` and `{1, "a"}` are errors, as in TLC.
- Lazy sets: `Nat`, `Int`, `STRING`, `SUBSET S`, `[S -> T]`, `[a : S]`,
  `S \X T`, `Seq(S)`, and set operations and filters over infinite sets.
- Every expression form, `EXTENDS`, `INSTANCE ... WITH` (named, with parameters),
  `LET`, `RECURSIVE`, `LAMBDA`, operator arguments, recursive functions,
  priming and `UNCHANGED` on a pair of states.
- Naturals, Integers, Sequences, FiniteSets, TLC, Bags, Randomization and most
  of TLCExt, written in PHP as TLC writes them in Java, with TLC's error messages.
- The [community modules](https://github.com/tlaplus/CommunityModules)
  (SequencesExt, FiniteSetsExt, Functions, Folds, Graphs, Bitwise, Json, CSV,
  IOUtils, SVG, ...) and the TLAPS library modules come with TLA-PHP, in
  `modules/`. A module of the same name beside the specification wins.
- `.cfg` constants: values, model values, `<-` replacements, definition overrides.

Known differences from TLC in values and modules:

- TLC orders strings by when it first saw them; TLA-PHP orders them
  alphabetically. Sets of strings may print in another order, and a search that
  stops at a violation may have visited a few states more or fewer.
- Some sets of integers print as `1..3` where TLC prints `{1, 2, 3}`, or the other way round.
- `PrintT` may print more or fewer lines than in TLC where it is inside a set, a function or a definition, because each evaluates
  these when it needs them. TLC also prints again when it writes a trace.
- Records print their fields in alphabetical order, TLC in the order they were written.
- `IOExec` and its variants are refused: a specification does not get to run
  programs. `TLCEvalDefinition`, `Trace`, `IOSerialize` and `IODeserialize` are missing.
- `NodesOfDirectedMultiGraph` of the SVG module places the nodes on an ellipse.

## The model checker

- `INIT`/`NEXT` or `SPECIFICATION`, with fairness, `INVARIANT`, `PROPERTY` (`[]P` becomes an invariant,
  `[][A]_v` an action property, state-level conjuncts are checked on initial
  states), `CONSTRAINT`, `ACTION_CONSTRAINT`, `VIEW`, `SYMMETRY`, `CHECK_DEADLOCK`.
- TLC's state generation: conjuncts in order, `x' = e` assigns or compares,
  `x' \in S` and `x' \subseteq S` enumerate, `\/`, `\E`, `IF` and `CASE`
  branch, `UNCHANGED`, `[A]_v`, `<<A>>_v`, definitions expanded with lazy
  arguments, `ENABLED`.
- Temporal properties: `[]`, `<>`, `~>`, `WF_v`, `SF_v` and their boolean
  combinations, under the fairness of the specification, with quantifiers over
  constant sets. Actions may appear only as `[]<>A` and `<>[]A`, as in TLC. The
  counterexample ends in `Stuttering` or in `Back to state N`.
- Breadth-first search with TLC's counts: states generated, distinct states,
  depth; constraints, deadlock, and traces printed as TLC prints them, with
  action names and positions. A progress line every minute.
- `TLCGet("level")`, `TLCGet("distinct")`, `TLCGet("stats")` and the other statistics.
- `ALIAS`, `POSTCONDITION`, `CounterExample`, and `\cdot` between actions.
- Simulation: `-simulate` and `-generate`, with the same properties, constraints
  and traces.
- `RandomElement` chooses from the seed printed on the first line; `-seed N`
  repeats a run, with any number of workers. The choices are not those TLC makes
  with the same seed.
- `.cfg` overrides as SANY and TLC apply them: an override reaches every module
  that shares the definition, not instances with substitutions; `[Mod]`
  overrides a definition of module `Mod` only.
- Constant definitions are evaluated once, and constant operators remember
  their results, as TLC does.
- Arguments are evaluated when the operator first uses them, so `v'` in the body
  of `Op(v)` is the next value of the variable passed.

On the [tlaplus/Examples](https://github.com/tlaplus/Examples) models that TLC
checks in 30 seconds or less, or has no time recorded for (162), TLA-PHP gives
TLC's result on 151: 125 with the same distinct states, states generated and
depth, and 26 that have no counts recorded. None gives a different result. Of the
other 11, four take more than 150 seconds with 2 or 3 workers, four need more memory
than they were given (3 to 6 GB for all workers), one demands a single worker (and then
agrees), and two run a shell command from the specification, which TLA-PHP refuses to
do. Several workers need more memory than one, so a large model may need `-workers 1`.
To run that comparison:

```bash
php scripts/check-corpus.php corpus/examples --max-runtime=00:00:30 --jobs=4 --workers=4
```

## Performance

- `-workers N` (or `auto`, one per core) forks N processes that compute
  successors and check invariants. The parent merges their results in queue
  order, so the result, the counts, the trace and the exit code are those of
  one worker. It needs the pcntl extension (Linux, macOS). As with TLC's
  workers, `Print` output may interleave and `TLCGet`/`TLCSet` are per worker.
- `bin/tla` runs itself again without Xdebug, which slows every call and turns
  off the JIT, and with OPcache's JIT on. `TLA_PHP_ALLOW_XDEBUG=1` keeps Xdebug.
  Where there is no Xdebug, `-d opcache.enable_cli=1 -d opcache.jit=tracing
  -d opcache.jit_buffer_size=128M` makes a long check a quarter to a third faster.
  `tla php` does not gain from the JIT, and turns it off.
- Expressions, actions and initial predicates are compiled once to nested PHP
  closures, so checking a state walks no syntax tree. Names, instances and the
  variable each `x' = e` assigns are settled while compiling.
- A check that takes longer than a quarter of a second goes on with PHP that
  TLA-PHP writes for the model: one function for each action, and one for each
  definition. Each goes through a file in the temporary directory, which only
  you can read and which is deleted once it is loaded, because OPcache takes
  files only. Without OPcache, or where no file can be written, the same text
  is evaluated. Names of the model are in it only when they are plain
  identifiers; its strings never are. `-coverage` counts with closures.
  `TLA_PHP_WRITE=0` keeps the closures, and `TLA_PHP_WRITE=1` writes from the
  start: the answers are the same, and if you ever see another one, please
  report it.
- Constant definitions are evaluated once, and results of constant operators
  are remembered.

Seconds that some models of the Examples repository take with one worker, and
that TLC 2 takes with one worker on the same computer (Ryzen 7 7800X3D, PHP 8.5
with the JIT, OpenJDK with the serial collector). They are the median of three
runs for TLA-PHP and one run for TLC, and include the start of PHP and Java:

| Model | Distinct states | TLA-PHP | TLC |
| --- | ---: | ---: | ---: |
| nbacg_guer01 | 24,922 | 1.7 | 3.2 |
| MCFlashWithMutexLive | 8,096 | 2.4 | 8.3 |
| TokenRing (EWD426) | 46,656 | 3.1 | 1.7 |
| Barriers | 29,279 | 3.3 | 2.7 |
| SimplifiedFastPaxos | 1,207 | 3.5 | 1.4 |
| Disruptor_MPMC | 112,929 | 5.4 | 3.2 |
| bcastByz | 14,424 | 11 | 9.6 |
| GameOfLife | 65,536 | 21 | 7.4 |
| BufferedRandomAccessFile | 3,316 | 48 | 34 |

Models whose time goes to recursive operators over sets, as GameOfLife does, are
at the slow end. To time a fixed set of models:

```bash
php scripts/bench.php corpus/examples --jobs=1 --workers=8
```

Known differences from TLC in checking:

- A trace names each action as `<Name line L, col C of module M>`, without
  TLC's `to line ...` end position, except with `-tool`.
- Temporal properties are checked once, when the search ends; TLC also checks
  them from time to time during the search, so it may stop earlier. The state
  graph and the values of the property's predicates are kept in memory.
- An evaluation error inside a temporal property exits with 75; TLC reports an
  unexpected exception and exits with 255.
- In an instance `WITH x <- e`, `ENABLED A` asks for a value of `x'`, not for
  values of the variables of `e`, as "Specifying Systems" defines it.
- A `POSTCONDITION` that names nothing exits with 151, and one that is constantly
  false with 10; TLC exits with 255 for both.
- A temporal property that is true of every behavior, whatever the specification,
  is accepted; TLC exits with 77.
- When no state satisfies the initial predicate, the check ends without errors, as
  in TLC, and says so in a warning.
- An error inside a proof, which SANY reports, is only found by `tla prove`.
- `-coverage` prints how often an expression was evaluated, not the cost that TLC
  adds for some. The number of values of a variable is exact; TLC estimates it. An
  action of an instance has the place of its definition; TLC gives that of the
  `INSTANCE`, and puts its actions together. TLC also counts the states that it
  computes again for temporal properties, and the bodies of constants replaced in
  the configuration. A `LAMBDA` passed as an argument is counted at each call.
- With `-continue` the exit code is that of the first error; TLC exits with 0 and
  says that no error was found.
- Checkpoints are written only with `-checkpoint`; TLC writes one every 30 minutes.
  With other settings TLC warns and goes on; TLA-PHP does not start.
- `-dump dot,constrained` draws the states that a `CONSTRAINT` leaves out; TLC also
  draws steps that a later conjunct of the action refuses. `strict` draws one edge
  between two states; TLC may drop others. With temporal properties TLC writes a
  second file, `_liveness.dot`.
- `-maxSetSize` is the limit of every set that is enumerated; TLC looks at it only
  when some sets grow.
- `-generateSpecTE` writes a file only when asked; TLC does it after each error,
  unless `-noTE` is given. TLC also saves the trace in a binary file.
- `-loadTrace json` compares values as JSON, so it follows traces with model values
  and sets, where TLC finds no state. A set of strings that TLC wrote in another order
  does not match. The formats `tlc`, and `-dumpTrace` other than `json` and `tla`, are
  not there.
- An action is named after the disjunct of the next-state relation that it is; when
  that relation has only one, a trace says `Action`, and TLC its name.
- Temporal properties are checked when all states are known. TLC also looks after three seconds and then now and then,
  so of two errors it may report the other one; with `-lncheck final` it does as TLA-PHP.
- Not yet: `-debugger`, `-aril`, `-suppressMessages`, `-messagesAsErrors` and
  `-generateSpecTE nomonolith`.

`scripts/compare-with-tlc.php` runs the same models with TLC itself and compares
the exit code, the counts and the error. With `--mutations=N` it also changes
them at random in N ways, so that both tools must find the same mistakes.
`scripts/compare-values-with-tlc.php` does so with random expressions, and compares their values:

```bash
php scripts/compare-with-tlc.php tla2tools.jar corpus/examples --mutations=300 --seed=1
php scripts/compare-values-with-tlc.php tla2tools.jar --count=900 --wild=100 --seed=1
```
