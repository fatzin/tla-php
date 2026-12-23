# Proofs

`tla check` visits every state of one finite model. `tla prove` checks the proofs
written in a module, which hold for every value of its constants.

```tla
THEOREM Safety == Spec => []MutualExclusion
<1>1. Init => Inv
  BY DEF Init, Inv, TypeOK, I, ProcSet, Not
<1>2. Inv /\ [Next]_vars => Inv'
  ...
<1>3. Inv => MutualExclusion
  BY DEF Inv, I, MutualExclusion, Not, TypeOK
<1>4. QED
  BY <1>1, <1>2, <1>3, PTL DEF Spec
```

```console
$ bin/tla prove tests/fixtures/proofs/Peterson.tla
13 obligations: 13 proved. Finished in 0.3s.
```

It splits a proof into obligations, as TLAPM does: each may use the facts and
definitions that its step cites, and no others. A step that is not proved is
printed with its line and the facts it had, and the exit code is 3; 0 means that
every obligation was proved. A missing or `OMITTED` proof counts as not proved.

| Option | |
| --- | --- |
| `--theorem Name` | Only this theorem |
| `--line N`, `--line N-M` | Only the step at line N, or the steps that begin between two lines |
| `--timeout S` | Seconds for each way of proving an obligation (10) |
| `--stretch F` | Multiplies that time, as for a slower computer |
| `--workers N\|auto` | How many obligations to check at the same time (1) |
| `--method a,b` | Which ways to use: `search`, `temporal`, `solver` (all). Implies `--nofp` |
| `--solver 'command'` | Ask an SMT solver what is not proved otherwise: see below |
| `--summary` | Count the obligations and the missing proofs of each theorem, and prove nothing |
| `--strict` | Accepted for scripts written for TLAPM; it is always so here |
| `--verbose` | List every step, not only those not proved |
| `--nofp` | Neither use nor save what earlier runs proved |
| `--cleanfp` | Forget what earlier runs proved of this module |
| `--cache-dir DIR` | Where that is kept (`.tlacache`, beside the module) |

What was proved is remembered, so a second run only tries what changed. An
obligation is found by a hash of its goal, of all its facts and of the prover's own
code, so a new definition, fact or version of TLA-PHP makes it another one. Only
proofs are saved, not failures. Add `.tlacache/` to your `.gitignore`.

TLAPM sends obligations to Z3, Zenon, Isabelle and LS4. TLA-PHP has a prover of
its own, in PHP, and needs none of them: `SMT`, `Zenon`, `Isa`, `Auto` and `PTL`
in a proof are read, and only `PTL` changes how the step is proved. It covers
first-order logic with equality, sets, functions, records, tuples and sequences,
bags, integer arithmetic, `CHOOSE`, induction with the theorems of
`NaturalsInduction` and the like, `ENABLED` (`ExpandENABLED`) and propositional
temporal logic, where `WF`, `SF` and formulas such as `\A p \in S : WF_v(A(p))` may
also be taken whole. Linear arithmetic is done by eliminating variables, with rounding
for integers. Of products of variables it knows signs, order, squares and common
factors, which is not everything.

What to know about its answers:

- "Proved" is meant to be reliable; "not proved" only says that no proof was
  found. It may be false, need another fact or a smaller step, or be true and out
  of reach, above all with many cases, `ENABLED`, or products of variables.
- Theorems of the library modules (`FiniteSetTheorems`, `SequenceTheorems`, ...)
  and of other modules that yours extends are taken as true, as in TLAPM. So are
  ASSUME, AXIOM and steps marked `OMITTED`; the last are counted apart.
- There is no certificate that another tool checks, as Isabelle does for TLAPM.
  What supports the prover are its tests, and `scripts/fuzz-prover.php`, which
  tries to prove random formulas and compares with what the evaluator says of them,
  or, for temporal formulas, with random behaviors.

On the proofs of [tlaplus/Examples](https://github.com/tlaplus/Examples), which
their authors checked with TLAPM and its solvers, it proves 6,806 of the 6,877
obligations with 3 seconds for each (99%), and every one in 54 of the 75 modules. Of
the others, 28 have no proof in the module or an `OMITTED` one, and 43 are not
proved. With 10 seconds for each it proves one more.

```bash
php scripts/check-proofs.php corpus/examples --timeout=3
php scripts/fuzz-prover.php --count=2000 --seed=1
```

## An external solver

`--solver 'z3 -smt2'` asks an SMT solver that you have installed for what TLA-PHP does
not prove itself. It is never looked for: without the option nothing is run. The
command gets the name of an SMT-LIB 2 file as its last argument, and its answer counts
only when it is `unsat` and nothing else. Such a step is listed as "proved by the
external solver" and counted apart, because it is as reliable as that solver and the
translation in `src/Proof/SmtLib.php`.

The option is new. It was tested with scripts that play the part of a solver, and not
yet with a real one.
