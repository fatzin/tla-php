# The database

The simulated database takes the statements that your framework sends, and answers as MySQL 8 or PostgreSQL 16 would: values, errors,
waits and deadlocks. It parses SQL, so raw queries work as well.

Which one it is comes from the configuration of the project: `.env`, `config/packages/doctrine.yaml`, `config/database.php`, `config/db.php`
and the like. `#[Scenario(database: 'postgres')]` and `--database postgres` say it for a scenario or a run. When nothing says it, it is MySQL,
and the notes say so.

## Tables

Tables come from the migrations, from Doctrine's mapping, or from `Model::table()`. Unique keys, foreign keys, NOT NULL and numbers that
count up are enforced, and the types of the columns too.

```php
Model::table('coupons', ['id' => 'integer', 'code' => 'string(20)', 'used' => 'integer', 'ends_at' => '?datetime'], unique: [['code']]);
```

A `?` allows NULL. The types are `string(50)`, `varchar(n)`, `char(n)`, `text`, `uuid`, `json`, `tinyint`, `smallint`, `mediumint`, `integer`, `bigint`,
`unsigned`, `decimal(8,2)`, `float`, `bool`, `date`, `datetime`, `binary` and `blob`. A value of a `decimal` is a text, such as `'19.90'`; a `BcMath\Number` can be given for one.

## SQL that is understood

- `SELECT` with joins, sub-queries, `EXISTS`, `GROUP BY`, `HAVING`, `ORDER BY`, `LIMIT`, `DISTINCT`, `CASE`, derived tables and `WITH`;
- `INSERT` with several rows, `INSERT IGNORE`, `INSERT ... SELECT`, `ON DUPLICATE KEY UPDATE`, `ON CONFLICT`, `RETURNING`;
- `UPDATE` and `DELETE`, also with joins: `UPDATE a JOIN b ... SET` and `DELETE a FROM a JOIN b` of MySQL, `UPDATE a SET ... FROM b` and
  `DELETE FROM a USING b` of PostgreSQL, and `WITH x AS (UPDATE ... RETURNING ...)`;
- `FOR UPDATE`, `FOR SHARE`, `FOR NO KEY UPDATE`, `SKIP LOCKED`, `NOWAIT`, `OF`, `GET_LOCK()`, and the advisory locks of PostgreSQL;
- `DISTINCT ON` and `= ANY('{1,2}')` of PostgreSQL;
- JSON: `->`, `->>`, `JSON_EXTRACT`, `JSON_UNQUOTE`, `JSON_CONTAINS`, `JSON_LENGTH`, `JSON_SET`, `JSON_REMOVE`, `@>`, `jsonb_set`, `jsonb_array_length`;
- transactions, savepoints and isolation levels.

Window functions, `UNION`, recursive `WITH`, `REPLACE`, `MERGE`, `VALUES` as a table, full-text search, triggers, views and stored procedures are refused, with the
place in the statement. Use `#[Bind]` for the class that sends such a query, or leave that part out of the scenario.

## Transactions and locks

This is how MySQL does it. [PostgreSQL](#as-postgresql) differs in a few points.

- Under *read committed* a statement sees what is committed when it starts. Under
  *repeatable read* a plain SELECT sees the snapshot of the first one, while UPDATE, DELETE and
  locking reads see the newest rows. Under *serializable* plain reads take shared locks.
- A cycle of processes that wait for each other is a deadlock. The one that closes it gets
  the exception its framework throws, and its transaction is rolled back. Its locks go to the others in the
  cycle before it can try again.
- An error inside a transaction only undoes its statement, as in MySQL. The locks it took stay:
  two transactions that try to insert the same key and then update that row are a deadlock.
- A new row shares the lock of its parent, the row its foreign key names. Two transactions that
  add a child and then update the parent are a deadlock too.
- From *repeatable read* on, a statement that locks what it finds also keeps others from
  inserting rows with its condition (a gap lock).
- An UPDATE answers how many rows it changed, not how many it found: 0 when the row already
  had those values. `ON DUPLICATE KEY UPDATE` counts 2 for a row it changed. A connection opened with
  `MYSQL_ATTR_FOUND_ROWS` counts the rows it found: the option is read from `new PDO()`
  and from the settings given to the connection of Yii 2 or Laminas. In `config/database.php` of Laravel, in Doctrine's
  configuration and in CodeIgniter's it is not read.

## Values, as MySQL has them

What a column has no room for is refused, as in the strict mode of MySQL: a text longer than its column (1406), a number
out of the range of its type (1264), a value that is not in an ENUM (1265), a day that does not exist (1292). The sizes come from the
migrations or the mapping, and `Model::table()` takes them too: `string(50)`, `varchar(n)`, `char(n)`, `text`, `tinyint`,
`smallint`, `mediumint`, `integer`, `bigint` and `decimal(8,2)`. Without the strict mode, which is what CodeIgniter's `strictOn`
and Laravel's `'strict' => false` say, and in an INSERT IGNORE, MySQL cuts the value and goes on. The model does too, with a note.

SUM and AVG of integers and decimals come as text, as MySQL gives them to PDO: `'12'` and `'6.0000'`. So
`$query->sum('total') === 12` is false where the framework does not cast. CakePHP casts them.

A column that does not exist is an error (1054) in every clause, ORDER BY too, and also when the table is empty. One
that two joined tables have needs its table (1052).

`SET a = a * 2, b = a / 4` runs from left to right, as in MySQL, so `b` sees the new `a`. `"text"` in double quotes is text.
A JSON column keeps what MySQL makes of it: a space after `:` and `,`, and the shorter keys first.

Text is compared as MySQL does by default, with the collation `utf8mb4_0900_ai_ci`: `'José' = 'jose'` is true. That goes for `=`, IN, LIKE,
DISTINCT, GROUP BY, ORDER BY and unique keys, so `Ana@x.com` and `ana@x.com` cannot both be in a unique column. When that decided
something, a note says so, since PostgreSQL does tell them apart. JSON, binary columns and those with a collation that ends in `_bin` or
`_cs` are compared exactly. The collation is read from the column, the table or the connection in the migrations or the mapping, from `COLLATE` and
`BINARY` in SQL, and from `Model::table('items', ['code' => 'string collate utf8mb4_bin'])`.

A date is compared with text as a time: `'2024-01-01'` is midnight, and text that is no date is an error (1525).

A query that reads a column with several values in one group is an error (1055, or 1140 without GROUP BY), and so is DISTINCT in the order of a
column that is not selected (3065). That is the default mode of MySQL. What follows from the grouped columns by a key or an
equality is allowed. Without the strict mode it is a note, and the value is that of the first row. `ORDER BY 2` is the second column.

PDO follows the emulated prepares that it uses with MySQL by default. The values of `execute([...])` go as text, so `LIMIT ?` with them is
an error (1064) and needs `bindValue($n, $limit, PDO::PARAM_INT)`. The wrong number of values, or a name the statement does not have, is
HY093. All ways to fetch are there, such as `FETCH_CLASS`, `FETCH_GROUP` and `FETCH_KEY_PAIR`. Two `PDO` objects of one process are two sessions in MySQL. The model has one for each process, so it refuses
to use the second while a transaction is open.

## As PostgreSQL

- Under *repeatable read*, an UPDATE, a DELETE or a locking read of a row that another transaction changed fails with
  `could not serialize access` (40001). Under *serializable*, so does one of two transactions that each read what the other wrote.
- An error inside of a transaction ends it: every statement after it fails with 25P02 until the rollback, and a commit rolls back.
  Catching the exception of a unique key and going on needs a savepoint, which nested transactions of Laravel and Doctrine make.
- An UPDATE answers how many rows it found, also when they already had those values.
- There are no gap locks: two transactions may insert rows that the condition of a locking read of the other one would have found.
- Text is compared exactly, except in `citext` columns. A value that does not fit the type of its column is an error (22P02), and so is a function that
  only MySQL has.
- `nextval()` and columns that count up take their numbers outside of the transaction, so a rollback leaves a gap.

## What is left out

These are simplifications of the model, and not of your code:

- a statement takes all its row locks at once, and looks again at every row after a wait. MySQL
  goes on from where it stopped, and may miss a row that was added before that point;
- so an `INSERT` that waits has added nothing yet. In PostgreSQL the others already meet the rows that it went through, and wait for them. A few deadlocks
  are missed that way;
- MySQL locks more than this: every row it reads without an index, and wider gaps;
- waiting for a lock of the database never times out;
- spaces at the end of a text count, as in `utf8mb4_0900_ai_ci`. In `utf8mb4_general_ci` and `utf8mb4_unicode_ci` they do not, and
  a few letters differ there too;
- letters of alphabets from outside Europe are in the order of their numbers, and keep their case;
- keys of a cache in the database are compared exactly, which MySQL does not do;
- decimals have at most 18 digits, and longer ones are refused;
- a column written with other upper and lower case than it was declared with is refused;
- without ORDER BY, rows come in the order of the primary key;
- a statement that joins other tables to the one it changes locks the rows it changes only, where MySQL locks those it reads as well.

[How far to trust it](accuracy.md) says how this was compared with the real ones.
