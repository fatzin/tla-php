# How far to trust it

TLA-PHP does not run your framework or your database. It runs your code on models of them, so a result is as good as those models. This page
says what they were compared with, and what still differs.

## What a result means

"No error found" covers the processes, the data and the number of crashes in the scenario, every
order of their steps, and nothing more. It also rests on the stand-ins being right. So each one was compared with
the running framework, with MySQL 8.4: the same small programs ran on both sides, and their answers were compared.

| Framework | Checks | Equal | Different | Refused |
| --- | --- | --- | --- | --- |
| Laravel 13.48.0 | 171 | 138 | 3 | 30 |
| Symfony 8.2.2 with Doctrine ORM 3.8.0 | 153 | 124 | 7 | 22 |
| CodeIgniter 4.7.7 | 91 | 83 | 2 | 6 |
| CakePHP 5.4.6 | 69 | 66 | 0 | 3 |
| Laminas (laminas-db 2.22.2) | 41 | 39 | 0 | 2 |
| Slim 4.16.3 | 34 | 34 | 0 | 0 |
| Yii 2.0.56 | 100 | 90 | 0 | 10 |
| Yii 3 (yiisoft/db 2.1.0, active-record 1.1.0) | 45 | 45 | 0 | 0 |
| PDO alone | 57 | 49 | 0 | 8 |

A shop written for this purpose, with factories, batches, resources, mail and files, answered 67 more questions on Laravel 13.48 with MySQL 8.4 and Redis 7, and all 67 answers are
equal: factories 18, batches and chains 12, the container 8, Redis 7, Eloquent 6, requests 6, mail and notifications 4, files 3, dates 3. phpredis and the real Faker were not compared.

Pages and commands followed, on Laravel 13: 74 answers about sessions, redirects, forms, cookies, uploads and rules, and 13 about commands of Artisan. All are equal.

"Refused" are checks that stop with a message, mostly since something is not modelled. What still differs:

- **Laravel**: with the store `array`, a lock that expired still belongs to its owner in `isOwnedByCurrentProcess()`, and here it does not. The object
  behind the facades `Cache` and `DB` is the store and the connection, not their managers;
- **Symfony**: the Doctrine transport rounds the time of a message up to the second and varies the delay of a retry by 10 %, so real retries come
  later. Messages from a queue lack `TransportMessageIdStamp` and `TrustStamp`. `refresh()` of an entity that was never
  saved throws `ORMInvalidArgumentException`, and Doctrine fails with a `TypeError`;
- **CodeIgniter**: it creates tables with `utf8mb4_general_ci`, where spaces at the end of a text do not count. It turns a
  warning of PHP into an `ErrorException` that can be caught, and here a warning ends the search;
- the names of the database, of a unique index or of an internal class in the text of some exceptions.

Nearly all of these checks run one process after another. Processes at the same time were compared for MySQL, by
`scripts/compare-with-mysql.php`, and for 57 scenarios of Laravel, by `scripts/run-on-laravel.php`, with the locks of its cache. The queues and the
other frameworks were not compared that way. Not compared at all: phpredis, the Redis
transport of Messenger, mailers, and HTTP clients other than the fake of Laravel.

## Whole applications

A scenario that [sends requests](routes.md) uses no stand-ins for the framework: the real code of `vendor/` is interpreted, up to the database, the queue, the cache, the clock and the network. Ten
applications were asked the same things on PHP with MySQL 8.4 and here. Status, headers, body and all rows in the end are compared, for one request after the other:

| Application | Cases | Requests and commands | Equal |
| --- | --- | --- | --- |
| Laravel 13.48.0, with Sanctum | 47 | 86 | all |
| Symfony 8.2.2, with API Platform 5.1.0 and Doctrine ORM 3.8.0 | 57 | 88 | all |
| Slim 4.16.3, CodeIgniter 4.7.7, CakePHP 5.4.6, laminas-mvc 3.8.0, Mezzio 3.29.0, Yii 2.0.56, Yii 3 | 15 each | 55 or 56 each | all |
| Pages without a framework: sessions, `mysqli`, PDO, forms, files | 23 | 76 | all |

The seven smaller frameworks have the same shop, each written as that framework wants it: rules of forms, an address that is there already, login with a session, messages that are shown once, CSRF tokens,
orders with nested transactions, pages of orders with their lines, versions of rows, orders that are deleted but stay, a cache in a file, error pages and a command. `tests/Php/FrameworkAppsTest.php` also looks
for races in them, two to four in each, which have to be found, and at the correct version of each, which has to end in "No error found". They were only compared with MySQL.

`tests/Php/RoutesTest.php` starts from nothing in each of them: `tla routes` has to list the route with a known race, and `tla new` to write a scenario that finds it.

These applications were written for this purpose and are small. An application of yours uses more of its framework, and may meet something that is not
modelled: that is a message with a file and a line, and not a wrong answer. Requests at the same time were not compared with a running server in this form.

## PHP itself

`tla php` runs code with an interpreter of its own, so the language can differ too. `scripts/check-phpt.php` measures that with the official tests of PHP, the `.phpt`
files of php-src, as test262 does for JavaScript. Two figures count, and both are from the same 13,808 tests:

- **90.9 % of all tests pass** (12,558 of 13,808);
- **96.2 % of the tests that PHP itself passes** (12,516 of 13,006). PHP 8.5.13 ran all of them on the same machine, in a container without a network. It skipped 703, mostly
  those for Windows, for 32 bits or for an extension that is not there, and 99 failed there.

```bash
git clone --branch PHP-8.5 https://github.com/php/php-src.git
php scripts/check-phpt.php php-src --jobs=8
php scripts/check-phpt.php php-src --filter=Zend/tests/closures --show=wrong --output
```

For the second figure, `run-tests.php` of php-src writes what the real PHP does. It runs the tests for real, so use a container without a network:

```bash
php run-tests.php -W results.txt Zend/tests ext/spl/tests
php scripts/check-phpt.php php-src --filter='^(Zend|ext/spl)/tests' --real=results.txt
```

`check-phpt.php` never runs a test with the real PHP. Each test gets a process of its own, with 20 seconds of processor time and 512 MB of memory, and the interpreter runs it as the command line of PHP would. The output is
compared by the rules of `run-tests.php`. Both sides used the commit `d25256ef85f24680994e1a8ace51d565309bb1ba` of php-src:

| Tests of | Tests | Passed | Wrong | Refused | Not applicable | Passed of all | PHP 8.5.13 passes | Passed of those |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `Zend/tests` | 5,446 | 5,127 | 140 | 49 | 130 | 94.1 % | 5,311 | 96.4 % |
| `ext/bcmath/tests` | 170 | 168 | 0 | 1 | 1 | 98.8 % | 169 | 99.4 % |
| `ext/ctype/tests` | 49 | 48 | 0 | 0 | 1 | 98.0 % | 48 | 100.0 % |
| `ext/date/tests` | 710 | 692 | 3 | 2 | 13 | 97.5 % | 694 | 99.7 % |
| `ext/hash/tests` | 87 | 82 | 0 | 3 | 2 | 94.3 % | 85 | 96.5 % |
| `ext/json/tests` | 97 | 90 | 4 | 1 | 2 | 92.8 % | 93 | 96.8 % |
| `ext/mbstring/tests` | 458 | 440 | 10 | 4 | 4 | 96.1 % | 449 | 97.3 % |
| `ext/pcre/tests` | 176 | 164 | 3 | 3 | 6 | 93.2 % | 169 | 96.4 % |
| `ext/random/tests` | 70 | 69 | 0 | 0 | 1 | 98.6 % | 69 | 100.0 % |
| `ext/reflection/tests` | 547 | 530 | 7 | 3 | 7 | 96.9 % | 535 | 98.3 % |
| `ext/spl/tests` | 803 | 772 | 17 | 9 | 5 | 96.1 % | 799 | 96.6 % |
| `ext/standard/tests` | 3,961 | 3,235 | 59 | 109 | 558 | 81.7 % | 3,409 | 94.3 % |
| `ext/uri/tests` | 336 | 328 | 2 | 0 | 6 | 97.6 % | 329 | 99.7 % |
| `tests/basic` | 139 | 101 | 2 | 23 | 13 | 72.7 % | 126 | 80.2 % |
| `tests/classes` | 283 | 282 | 1 | 0 | 0 | 99.6 % | 283 | 99.6 % |
| `tests/func` | 14 | 13 | 0 | 1 | 0 | 92.9 % | 14 | 92.9 % |
| `tests/lang` | 294 | 278 | 2 | 1 | 13 | 94.6 % | 281 | 98.9 % |
| `tests/output` | 95 | 74 | 6 | 0 | 15 | 77.9 % | 75 | 90.7 % |
| `tests/run-test` | 13 | 11 | 1 | 0 | 1 | 84.6 % | 12 | 91.7 % |
| `tests/security` | 51 | 45 | 1 | 0 | 5 | 88.2 % | 47 | 95.7 % |
| `tests/strings` | 9 | 9 | 0 | 0 | 0 | 100.0 % | 9 | 100.0 % |
| **all** | 13,808 | 12,558 | 258 | 209 | 783 | 90.9 % | 13,006 | 96.2 % |

- **Wrong**: another answer. This is the dangerous kind. A test that is refused counts as wrong too, when what it printed before already differs;
- **Refused**: the interpreter stopped with a message that something is not supported, or passed a limit;
- **Not applicable**: the test needs something that is not there: another system, by its own `SKIPIF` (601), an extension, mostly `zend_test` (144), settings of php.ini (16), and other reasons (22). An extension that is only partly there, such as `dom` or `session`, counts as there, and what it lacks is refused. Such a test counts as one that does not pass, in the first figure always, and in the second when PHP passes it.

These 13,808 tests are the language and the extensions that a common PHP 8.5 has. php-src has 9,113 more, which were not run: those of optional extensions, such as `dom`, `mysqli`, `soap`, `gd`, `intl` and `opcache`,
and those of the servers in `sapi/`. `--filter=` without a pattern takes them all.

What is wrong most (221 tests that PHP passes):

- a program that uses up its memory: where exactly it stops, and what still runs after that;
- when an object goes, and in which order: cycles that the collector finds, fibers and generators inside of destructors, `WeakMap`;
- `http://` against a server that the test starts;
- the text of `var_dump()` for an array that is inside of itself through an object, and numbers of objects after errors;
- a handler of errors that changes the variable that PHP is working on;
- some functions run in the PHP that runs TLA-PHP. The tests are newer than PHP 8.5.13, so a mistake that was corrected later is still there.

What is refused most (176 tests that PHP passes): programs outside of PHP (`exec()`, `proc_open()`), `debug_zval_dump()` with its counts of references, loops that do not end, and how much `gc_collect_cycles()` finds.

This is the interpreter with everything it has. A scenario and a class are checked in every order, so more is refused there, with a message: `Fiber`, files outside of a whole application, and
random numbers that are not listed with `Model::choose()`.

A figure over all tests says little about one application: many of them are about rare corners. Programs in `tests/fixtures/php-run/` and `tests/fixtures/php-cli/`
must print the same as the running PHP, from 8.3 to 8.6.

### Numbers of BcMath

`BcMath\Number` of PHP 8.4 works in whole programs, scenarios and checked classes. The PHP that runs TLA-PHP does the arithmetic, so the digits, the scales and the messages are those of its version.
`scripts/compare-numbers.php` runs random expressions with operators, comparisons, methods, casts and functions of PHP, a fifth of which throw, in PHP and in the interpreter, and compares all that they print:

```bash
php scripts/compare-numbers.php --count=15000 --seed=1
```

30,000 of them in each of PHP 8.4.29, 8.5.13 and 8.6.1 (seeds 41 and 42) gave no difference. In a scenario one in 40 is refused, nearly always because PHP only warns there, as for `(int) $number`,
which is 1 whatever the number is.

## The databases

`scripts/compare-with-mysql.php` and `scripts/compare-with-postgres.php` run random statements of two processes on the real database and on the model, and compare every answer, wait and
deadlock, and all rows in the end.

**MySQL 8.4**, 3,000 schedules for each level:

| | *read committed* | *repeatable read* | *serializable* |
| --- | --- | --- | --- |
| equal, or the same deadlock | 2,843 | 2,285 | 2,185 |
| waits only in MySQL | 99 | 633 | 652 |
| a deadlock only in MySQL | 44 | 74 | 151 |
| waits only in the model, or one side waits longer | 14 | 8 | 12 |
| another answer | 0 | 0 | 0 |

Most of the waits are inserts next to rows that somebody has locked, since the gaps of MySQL are wider than those of the model. So a deadlock can happen that TLA-PHP does not show. The first
run with *repeatable read* had one other answer, about a primary key that was deleted and used again. It was a mistake of the model, and the table is from after the correction.

**PostgreSQL 16**: in 3,000 schedules with *read committed*, 2,993 were equal. In six, an INSERT waited in PostgreSQL only, and in one a
foreign key failed there, as a statement read again what it had read before a wait. *Repeatable read* had the same six. Under *serializable*, 55 of 3,000 differ in which transaction
fails, since PostgreSQL decides by the pages it read, and the model by the rows. JSON, joins in UPDATE and DELETE, and error messages were compared with 65 statements of their own.

## The stand-ins

`scripts/compare-stubs.php` compares the methods of a stand-in with real source on disk:

```bash
php scripts/compare-stubs.php stubs/laravel.php path/to/laravel/framework/src
```

This was done with Laravel 13.48 and Symfony 8.3-dev. For Symfony, the code of the message bus, its worker and
retries, `CacheInterface::get()` and the clock was also read side by side.
For Laravel, the code of `firstOrCreate()`,
`createOrFirst()`, `updateOrCreate()`, `increment()`, `$touches`, the queue worker and `WithoutOverlapping` was
also read side by side, and the callbacks after a commit gave the same as the real class in 1500 random sequences of
transactions, both run by the interpreter of TLA-PHP.

`tests/Php/RealAnswersTest.php` keeps many of these answers. Its checks ran in Laravel 13.48 with MySQL 8.4 and Redis 7, or with PDO alone, and the stand-ins must
give the answers that were written down there. The fixtures in `tests/fixtures/scenarios/*/behavior/` do that for the other frameworks.
