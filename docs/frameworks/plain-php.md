# Plain PHP

## Pages

An application of pages, such as `public/redeem.php` with `$_POST`, `mysqli`, sessions and `echo`, runs as it is:

```bash
tla routes
tla new '/redeem.php'
```

writes a scenario that sends the page two requests. Sessions, cookies, headers, `exit`, includes and files work as they do under a web server, also the lock of a session: two requests of one browser
wait for each other, and those of `$app->as(...)` are of two browsers. The tables come from a `.sql` file: `Model::schema('schema.sql')`. [Checking a route](../routes.md) has the rest.

## Classes with PDO

A scenario gets a `PDO` as a parameter, and classes are found through the `autoload` of `composer.json`, or in the file of the scenario itself.
`tla new 'Wallet::withdraw'` guesses the tables and their columns from the SQL of the method. Correct them where the guess is wrong: the types matter for comparisons and sums.

<!-- tla: exit 12 -->
```php
<?php

use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

final class Wallet
{
    public function __construct(private PDO $pdo)
    {
    }

    public function withdraw(int $id, int $amount): bool
    {
        $query = $this->pdo->prepare('SELECT balance FROM wallets WHERE id = ?');
        $query->execute([$id]);
        if ($query->fetchColumn() < $amount) {
            return false;
        }
        $this->pdo->prepare('UPDATE wallets SET balance = balance - ? WHERE id = ?')->execute([$amount, $id]);

        return true;
    }
}

#[Scenario]
final class WithdrawScenario
{
    public function setUp(): void
    {
        Model::table('wallets', ['id' => 'integer', 'balance' => 'integer']);
        Model::insert('wallets', ['balance' => 100]);
    }

    #[Process(times: 2)]
    public function withdraw(Wallet $wallet): void
    {
        $wallet->withdraw(1, 80);
    }

    #[Invariant]
    public function isNeverNegative(): bool
    {
        return Model::rows('wallets')[0]['balance'] >= 0;
    }
}
```

The fix lets one statement check and write:

<!-- tla: exit 0; replaces Wallet::withdraw -->
```php
public function withdraw(int $id, int $amount): bool
{
    $update = $this->pdo->prepare('UPDATE wallets SET balance = balance - ? WHERE id = ? AND balance >= ?');
    $update->execute([$amount, $id, $amount]);

    return $update->rowCount() === 1;
}
```

## What is modelled

`PDO` and `PDOStatement` with their modes of errors and fetching, transactions, `lastInsertId()`, `Redis` of phpredis and Predis, PSR-3, 6, 7, 11, 15, 16, 18 and 20, Guzzle with its
`MockHandler`, Doctrine DBAL, `mysqli`, and `illuminate/database` without Laravel. `pg_*()` functions are refused.

## Good to know

- **`new PDO(...)` in the code** works, whatever its DSN says: it is a connection to the simulated database. `pgsql:` in it makes the database PostgreSQL when nothing else names one.
- **A script of cron** is a process too: `$app->command('bin/expire.php')`.

Examples: [tests/fixtures/scenarios/plain](../../tests/fixtures/scenarios/plain).
