# Contributing

```bash
composer install
composer test
```

Tests need no database, no network and no framework. They run on PHP 8.3 to 8.6.
`sh scripts/test-in-parts.sh` runs the same ones faster, several files at a time.

## A wrong answer

"No error found" when there is one, or an error that cannot happen, is the most serious kind of bug here. Please report it with:

- the smallest class, scenario or specification that shows it;
- the command and its whole output;
- what really happens, and how you know: the real database, the real framework, or TLC.

Do not paste code or data of an application that you may not publish. A class with other names is just as useful.

## Something that is refused

TLA-PHP stops with a message at what it does not model. That is on purpose: it must never guess. If your application needs it, say which function
or class it is, and how your code uses it.

## Changing the code

- **The reference decides, not memory.** For `tla check`, it is TLC: `scripts/compare-with-tlc.php` runs both. For the interpreter, PHP
  itself. For the databases and frameworks, the real ones: [How far to trust it](docs/accuracy.md) lists the scripts.
- **When in doubt, refuse.** What is not modelled ends with an error that says the file and the line.
- **Every change comes with a test** that fails without it. A new rule of the prover also needs false formulas that must stay unproved.
- Examples in the documentation are tests too, in `tests/DocsTest.php`.
- Code from other projects needs a compatible license, and a line in [THIRD-PARTY.md](THIRD-PARTY.md).
