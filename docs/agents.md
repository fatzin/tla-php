# Guide for agents

Coding agents are good at reading code and bad at imagining two requests at once. So are people. TLA-PHP gives an agent a way to try, and an answer that does
not depend on how sure it sounds.

## Set it up

```bash
composer require --dev tla-php/tla
vendor/bin/tla skill
```

The second command copies the [skill](../skills/tla-php/SKILL.md) into `.claude/skills/tla-php`, where Claude Code finds it. For an agent that reads another file, such as
`AGENTS.md`, add these lines:

```text
Before you change code that reads something and then writes it, or that a queue or a webhook calls, check it with TLA-PHP:
run `vendor/bin/tla skill --stdout` and follow it. `vendor/bin/tla docs` lists the manual.
```

An agent without any access to the project can read [llms.txt](../llms.txt).

## What to ask for

- "Check whether two customers can redeem the same coupon, and fix it if they can."
- "Run `tla routes`, and check the first five."
- "Run `tla doctor`, look at the first ten hints, and tell me which of them are real."
- "This order was paid twice last week. Write a scenario that shows how, before you change anything."
- "I replaced the lock by a unique key. Is it still correct when the worker dies?"

## What an agent has to do

The skill says all of this in more detail.

1. **State the rule first**, in a sentence that the user would agree with, and that somebody promised: the docs, a comment, a test.
2. **See the scenario fail.** A property that was never false may be about nothing. Without a bug, take the lock out for a moment.
3. **Follow the counterexample in the code**, step by step. Each step has a file and a line.
4. **Change the code and not the scenario** to make it pass.
5. **Try to prove yourself wrong** before you call it a bug: is it on purpose, can a real caller do it, does the real code do it, does the fix take a protection away?
6. **Say what was not checked.** Two processes are two processes.

## Mistakes that agents make

| Mistake | Instead |
| --- | --- |
| Trusting a scenario that never reached the write | Read "threw every time" and "answered 409 every time", and look for the last write in the steps |
| Ten in stock, two buyers | One in stock |
| Each process with a row of its own | Both with the same row |
| `return $stock >= 0;` for code that writes a number it computed before | Count what was sold |
| Weakening the property until it passes | Ask the user what the rule is |
| Wrapping the code in a transaction, and calling it fixed | Lock the row, or let one statement decide |
| Changing the application so that the tool can read it | `#[Bind]` a fake in the scenario |
| "TLA-PHP proved that checkout is safe" | "No order of two payments of one order charges twice. A crash was not tried" |
| Reporting every hint of `tla doctor` as a bug | They are guesses: a scenario decides |
| Calling a documented choice a bug | Read the docs, the tests and the history first, and ask |
| Trusting a fake that does what the real system does not | Look up what it really does, or see the bug in the real code |
| A fix that passes the scenario and drops a check of who may see what | Say what the old code protected, and run the tests of the project |

## For scripts

`--json` works for `tla php`, `tla routes` and `tla doctor`, and [exit codes](cli.md#exit-codes) tell the results apart. `tla new ... --stdout` prints the scenario and writes nothing.
