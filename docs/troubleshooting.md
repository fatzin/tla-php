# Troubleshooting

`tla doctor` finds what is wrong with the project as a whole. This page is about the messages of a single scenario. All of them come with a file and a line.

## Something is missing (exit code 255)

| Message | What to do |
| --- | --- |
| `X is an interface: say what to use for it with #[Bind(X::class, ...)]` | Write a fake in the file of the scenario, and bind it. In Symfony, an interface with one class in `src/` is found without it |
| `#[Bind(X::class, ...)] does not reach a request`, `cannot reach a request` | [What `#[Bind]` can do for requests](scenarios.md#for-requests): bind the class of the application that uses it, or call the service instead of the route |
| `The container of the application is not there` | Symfony builds it: `APP_ENV=prod APP_DEBUG=0 php bin/console cache:warmup` |
| `X cannot be built here. ...` | The constructor needs something that is not modelled, often an SDK. Bind a fake that extends X and has an empty constructor |
| `Nothing says what $name of X is` | A parameter without a class: `#[Bind('$name', 'value')]` |
| `Nothing says what NAME is: put it in .env, or add ...` | `#[Bind('%env(NAME)%', 'value')]`. TLA-PHP reads `.env`, and not `.env.local` |
| `Nothing says what config('services.pay.token') is` | The key of `config/*.php` is not there: `Config::set()` in `boot()`, or add it |
| `X::y() is not modelled`, `The function y() is not modelled` | Bind a fake for your class that calls it, or move the call to a small class of your own and bind that |
| `This SQL is not modelled near ...` | [What SQL is understood](database.md#sql-that-is-understood). Bind the repository that sends it, or rewrite the query |
| `There is no table for ...`, `Table 'x' doesn't exist` | No migration or entity makes it: `Model::table('x', [...])` in `setUp()`. Entities are looked for in `src/` and in the file of the scenario |
| `There is no attribute App\AtEnd` | The `use TlaPhp\Php\Attribute\AtEnd;` is missing |
| `setUp() keeps a service in $x` | Each process has its own services: take it as a parameter of the method |
| `This calls itself too many times` | Two objects that build or serialize each other. Bind one of them |

Is it something that many applications use? Please open an issue with the smallest file that shows it.

## An error in the code (exit code 14)

**`Call to a member function getX() on null`** and **`Argument #1 must be of type X, null given`**: a column is NULL that your application always fills. The line says which
relation. Give it in `setUp()`: `Rows::add(Order::class, ['customer' => $customer])`.

**`PHP only warns here`**: PHP would go on with null, and TLA-PHP stops, since it is nearly always a mistake. An undefined array key in a request means that the
scenario sends too little: `Request::create('/', 'POST', ['quantity' => 1])`.

**`TypeError` about a fake**: a fake for a class has to extend it, and one for an interface has to implement it.

**The framework refuses it**, such as `The Entity ... has no field named ...`: that is what it would say in production, too.

## The application does not start (`tla routes`, `tla new 'POST /...'`)

- `There is no composer.json here`: name the directory with `--project DIR`.
- A class of a package is not found: run `composer install` in the project. Requests go through the real code of `vendor/`.
- `Nothing says what NAME is`: put it in `.env`. The environment is what this file says, and nothing else.
- `WARNING: the migrations of the application did not all run`, or `the migration ... did not run to its end`: the note says why, and the other tables are there. `Model::schema('schema.sql')` in `setUp()` takes the tables from a dump.
- `The application sends GET https://... to another server`: say what it answers, with `$app->http(...)` in `boot()`.
- `... is not modelled`: call [the service](scenarios.md) that has the race, without the rest of the application, and please open an issue.

## It never does its work

> WARNING: buy() threw every time, and never did its work.

> WARNING: POST /orders/1/pay in pay() answered 409 every time, so it never did its work.

> WARNING: nothing changed in anything that was tried, so only the state at the start was looked at.

The scenario proves nothing yet. The exceptions are listed below the result, and what the application said is below the warning. When nothing changed, look for
the `if` that was never true, and give `setUp()` or the constructor what it asks for. The usual reasons are a missing row, a user who is not logged in, a rule of
validation that the request breaks, and a role that the user does not have.

## The search does not end

- `The search was cut short` (exit code 2): fewer processes, fewer rows, or a fake for what does not matter. Three processes with ten steps each have millions of orders.
- Something that is different in each run, such as a random token in a row, makes every state a new one. Times, UUIDs and random strings of the frameworks are kept
  apart already. For your own, bind a fake that returns a fixed value.
- A loop that waits, `while (!$done) { sleep(1); }`, never ends when nobody sets `$done`. Give it a limit.
- `--max-states 1000000 --memory 8G` is the last thing to try.

## It finds nothing, and there is a bug

- **Are both processes at the same row?** Two users who buy two products share nothing.
- **Is it at the limit?** With a stock of 10, two purchases never go wrong.
- **Is the property too weak?** `stock >= 0` is true when an order got lost. Compare the number of orders with what is left.
- **Is it the level of isolation?** Try `--isolation repeatable-read` and `read-committed`.
- **Is it a crash, or a second delivery?** Try `--crashes 1` and `--redeliveries 1`.
- **Is it another system that does not answer?** Try `--failures 1`.
- **Is it in the notes?** A listener that could not be read does not run.

## It finds something, and it cannot happen

Read the notes first. If the framework or the database behaves in another way than the counterexample, TLA-PHP is wrong, and we want to know:
[How far to trust it](accuracy.md) lists what is known. A session lock of PHP, a load balancer that sends a user to one server, or a queue with a single worker can
hide a race for years. The scenario does not know of them, and the next change of the infrastructure removes them.

## The command itself

- **`Class "bcmul" not found`, `ext-bcmath`**: install the extension `bcmath`. The images `php:*` of Docker do not have it: `docker-php-ext-install bcmath`.
- **Composer finds `nikic/php-parser` 4**, for example because the project has Psalm 5, and TLA-PHP needs 5: try `composer require --dev -W tla-php/tla`. If another package insists on 4,
  install TLA-PHP in a directory of its own, and call it from the project: `composer require --working-dir=../tools tla-php/tla`, then `../tools/vendor/bin/tla doctor`.
- **`needs the intl extension in the PHP that runs this command`**: CakePHP and CodeIgniter need `intl` themselves. Run `tla` with the PHP that runs the application.
- **`MissingAppKeyException`** in Laravel: there is no `.env`, as after a fresh clone. `cp .env.example .env && php artisan key:generate`.
- **It is slow**: `tla` starts PHP again without Xdebug, unless `TLA_PHP_ALLOW_XDEBUG=1` is set. No other setting of PHP is needed.
  For the model of a specification, [Performance](tla-plus.md#performance) says what else helps.
  With `--project`, the first second or more goes to reading the code of the framework; the application then starts once, and every order goes on from a copy of it. So the number of states decides the rest: see how many there are in the last line,
  and use fewer processes, fewer rows or `--max-states`. A scenario that reads the database in `boot()` or in a service provider starts the application again for every order, which is much slower.
- **`needs fibers, which this PHP does not have`**: `TLA_PHP_NO_FIBERS=1` is set, as in the [playground](https://fatzin.github.io/tla-php/playground.html), whose PHP runs in a browser. Scenarios have the same answer without fibers, and code with `yield` is refused.
- **`--project needs the directory of an application`**: the one with the `composer.json`.
