# Changelog

## 0.1.0 (23 December 2026)

The first version.

- `tla check`: a model checker for TLA+ that follows TLC: invariants, deadlock, action and temporal properties with fairness, constraints,
  `VIEW`, `SYMMETRY`, `ALIAS`, `POSTCONDITION`, simulation, several workers, and the community modules.
- `tla prove`: checks TLAPS proofs with a prover written in PHP.
- `tla php` for a class: an exact translation to TLA+, or its code run in an interpreter, in every order of calls.
- The interpreter behind `tla php` is measured with the tests of PHP itself: it passes 96.2 % of those that PHP 8.5.13 passes ([how far to trust it](docs/accuracy.md)).
- `tla php` for an application: `#[Scenario]` runs requests, commands and jobs in every order on models of MySQL, PostgreSQL, Redis, caches,
  locks and queues, with stand-ins for Laravel, Symfony, Doctrine, CodeIgniter 4, CakePHP 5, Laminas, Slim 4, Yii 2 and Yii 3.
- `TlaPhp\Php\App`: a scenario sends requests to the whole application, with the real code of `vendor/`: Laravel, Symfony with API Platform, CodeIgniter 4, CakePHP 5, Laminas, Mezzio, Slim 4,
  Yii 2, Yii 3 and pages without a framework. Only the database, queue, cache, locks, files, clock and other servers are models.
- `tla routes` lists what an application answers to, and `tla new 'POST /path'` writes a scenario for a request, sends it once, and says what it answers.
- Tables from the application's own migrations, a dump of `mysqldump` or `pg_dump`, `SHOW` and `information_schema`.
- A scenario whose requests are refused in every order says so, instead of "No error found" alone.
- A scenario without a rule is compared with a queue: two at once must end as if one came after the other. `--serial` asks for it in the others.
- Attributes `#[Always]`, `#[View]`, `#[Symmetric]` and `#[Refines]` for classes, and all of them for functions without a class.
- A GitHub Action, and `tla php --github`, which show a problem beside its line in a pull request.
- `ChecksEveryOrder`, a trait to do the same in a test of PHPUnit.
- `tla doctor`, `tla new`, `tla docs` and `tla skill` for the first use, by people and by coding agents.
