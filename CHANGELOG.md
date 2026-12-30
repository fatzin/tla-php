# Changelog

## Not released

New:

- `tla tests` starts from the feature tests that a Laravel application has. Each test runs up to a request that changes something, and that request is sent twice at the same time. It says first what is different from one after the other. With no time for every order, those with the fewest switches from one request to the other come first, and it says how far it came.
- Functions of SQL with `OVER`: `ROW_NUMBER()`, `RANK()`, `LAG()`, sums and others, which Laravel uses for `limit()` in an eager load. `SET FOREIGN_KEY_CHECKS`, which `Schema::disableForeignKeyConstraints()` sends.
- Whole applications: pictures of GD, keys and signatures of OpenSSL, and constants that a library defines beside its class. A program that `proc_open()` starts is not there, and a raw socket connects to nobody. Names in the DNS are there, which libraries look at before they fetch a page.
- `\div` by a negative number is an error, as in the official TLC since 24 December 2026: TLA+ says only what it is for a positive one.
- The report starts with a warning when nothing changed in anything that was tried: a class whose methods never got past an `if`, or a scenario whose `setUp()` gives the processes nothing to do. A note names each method that could change its object and never did.
- `--failures 1`, or `#[Scenario(failures: 1)]`: one call to another system fails, before it did its work or after it, when only the answer got lost. It reaches HTTP, mail and queues of Laravel and Symfony, Guzzle and curl, and `Model::call()` in a fake.
- What a method returns is compared with its `@return`: `list<int>`, `int<0, 5>` and other types that PHP does not check.
- The skill for coding agents says how to try a fix on other data: kinds of ids, what is sorted one way and compared another way, types of parameters, and loops over pages.

These hid errors, or showed some that were not there:

- One of two requests was refused, as it is when they come one after the other, but had been the first to write something small, such as when its token was last used: that was told as an error.
- A row that was there before, with the number of a new row in another table, was taken for the new one, so an ending could look as if no serial order had it.
- A request that was refused, and before that only wrote what was there already, such as the time when a token was last used, counted as one that changed something.
- MySQL sorts an `ENUM` by the place of its values in the list and compares it as a text. Both were done as a text, so code that reads in batches after the last value seemed right, where it misses rows.
- Mail that was given to the SMTP transport of Symfony without its `Transport` factory was not recorded.
- A transaction that adds a row and deletes it again, or changes its unique key, keeps the old key until it ends, in MySQL and in PostgreSQL. Others that add the same key wait for it, so a lock in the database that is taken inside of a transaction can be a deadlock.

## 0.1.2 (25 December 2026)

New:

- Errors inside of packages, frameworks and ORMs: a scenario that takes `App` runs their real code. The documentation says so early now, and a refusal of a scenario without `App` does too.
- Large applications such as Sylius run in whole. TLA-PHP knows temporary tables, which Doctrine makes for entities that inherit, the lazy objects of PHP 8.4 that Doctrine marks and resets, `Composer\InstalledVersions`, `SET TRANSACTION ISOLATION LEVEL`, and `database()`, `hex()` and `unhex()` of MySQL.
- Locks of Laravel in the database, and other loops with `usleep()` and a clock, no longer make states without end. Sessions in the database make no orders of their own, so requests have up to 27 times fewer states.
- The report says more of what was not tried: a process that changed nothing in any order, a random choice through a helper such as `Arr::random()`, and a request that fails only when another comes in between.
- `Rows::add()` makes all rows of an entity that inherits.
- A search ends with a report before the memory of its container is full.

These hid errors, or showed some that were not there:

- `once()` of Laravel could give the value of another object, because `debug_backtrace()` had no objects in whole applications.
- SimpleXML: `(int)` of an element or attribute was always 1, and `children()` of a namespace was empty. The SimpleXML of PHP gives the answers now.
- A deadlock in a nested transaction ended the tool.
- The isolation level is the default of the database now: *repeatable read* for MySQL. It was *read committed* for both, which hid errors such as a row that a transaction cannot see. `--isolation read-committed` gives the old one.
- With `SESSION_DRIVER=array`, `as()` of a Laravel application was a guest and nothing said so. The user is logged in now, and a note names the driver.
- `#[Bind]` did not reach requests for a service of Laravel whose provider waits until somebody needs it, such as the dispatcher of jobs, and the report said that it did.
- XML with errors gave no warning, and `libxml_get_errors()` was always empty.
- A row that is its own parent, such as the root of a tree, was refused by its foreign key.
- A step could show the answer that another request got.
- Tables of Doctrine without a `naming_strategy` had other names than in the application.

## 0.1.1 (23 December 2026)

New:

- A [playground](https://fatzin.github.io/tla-php/playground.html) on the website runs TLA-PHP in the browser.
- Other programs can run a check with `TlaPhp\Tla` and get the report as an object: [docs/api.md](docs/api.md).
- `BcMath\Number` works in scenarios and checked classes, with the exact digits and scales of PHP.
- `tla check` is up to 13 times faster on large models: after a quarter of a second it writes PHP for the model. It now gives the result of TLC on 151 of 162 official models (147 in 0.1.0), and none with another.
- `tla doctor` finds locks that end before the commit and decisions made before the lock. `tla new` writes requests that do their work the first time, webhooks with a signature too.
- PDO has all fetch modes, and `getColumnMeta()` for MySQL. Sessions, `filter_input()` and `password_hash()` do more of what they do in PHP.
- The seven smaller frameworks are compared with the real ones in 15 cases each, and four races are looked for in each.

These hid errors, or showed some that were not there:

- `#[Bind]` was ignored for requests, so a fix that never ran could look right. It now reaches the services of Laravel and Symfony, and is refused where it cannot.
- A job of Laravel without `$tries` that is delivered twice does not run again. The report now warns of that, instead of "No error found" alone.
- A cache in `var/cache` or in a `.php` file belonged to one process. All of them see it now, so an old one is found.
- `tla check`: operators that call each other could be taken for constants, which gave wrong answers.
- `tla check`: to look for a value in a set with a typed model value is an error, as in TLC, and no longer FALSE.
- `--max-seconds` was ignored for a class with an exact translation.
- `decimal` casts of Eloquent went through a float, and lost digits of long amounts.
- `min()` and `max()` of two equal values gave the wrong one of them on PHP 8.4 and later.

Also fixed:

- `tla php` works where PHP has no `GLOB_BRACE`, such as Alpine Linux.
- What the file of a class includes is run, such as constants that it needs, and constants and functions of TLA-PHP itself are no longer seen by the code that is checked.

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
