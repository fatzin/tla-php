# Reading a counterexample

A counterexample is one order of events that breaks a property. It is the shortest one, or close to it, and every step in it is a
statement of your code. Take this one, of a coupon that can be used once:

```console
Not true when everything has finished: CouponScenario::isUsedOnce()
  at scenarios/CouponScenario.php:47

  1. redeem #1: select * from coupons where coupons.id = 1 limit 1 -> id 1, used 0, limit 1
       at app/Coupons.php:18
  2. redeem #2: select * from coupons where coupons.id = 1 limit 1 -> id 1, used 0, limit 1
       at app/Coupons.php:18
  3. redeem #1: update coupons set used = 1 where id = 1 -> 1 row, and ends
       at app/Coupons.php:23
       coupons 1: used 0 -> 1
       discounts: + null
  4. redeem #2: update coupons set used = 1 where id = 1 -> 0 rows changed, and ends
       at app/Coupons.php:23
       discounts: + null
```

| Part | Meaning |
| --- | --- |
| `redeem #1`, `redeem #2` | Which process does the step. `#[Process(times: 2)]` makes two of them |
| `worker (ChargeOrder)` | A worker of the queue, with the job it runs |
| `select ... -> id 1, used 0` | The statement with its values, and what the database answered |
| `at app/Coupons.php:18` | The line of your code that sent it |
| `coupons 1: used 0 -> 1` | What the step changed for everybody else. Inside of a transaction, nothing shows until the commit |
| `discounts: + null` | What `Model::record()` added |
| `worker: takes ChargeOrder from the queue (attempt 2)` | The job came again, after an exception or a crash |
| `time: 90 seconds pass` | The clock moved: a `sleep()`, `delays`, or a queue that waited for its worker |
| `deadlock: its transaction was rolled back` | The database chose this process to end a circle of waits |
| `dies here` | A crash, with `crashes: 1`. What was not committed is gone |
| `and ends` | The process has finished |
| `...` | A table with more than eight columns: those that are NULL, false or empty are left out |

## How to find the cause

1. **Start at the end.** Which step made the property false? Here step 4, the second discount.
2. **Ask what that process believed.** Go back to its last read: in step 2 it saw `used 0`.
3. **Find the step of the other process in between.** Step 3 changed what was read. The gap between step 2 and step 4 is the bug.
4. **Close the gap**: a lock from the read to the write, a condition in the write, a unique key, or one transaction instead of two.
   [Common bugs](common-bugs.md) has the usual ones.

Ask as well whether the property is right. "One discount each" may be too strict when a customer may use a coupon twice. A property that is
wrong is a finding, too: somebody has to decide what the code should do.

## Is it real?

Check three things before you call it a bug:

- **Read the notes** at the end of the report. They list what was assumed: which database, which queue, listeners that could not be read, a
  validator that finds nothing wrong. A counterexample that depends on one of them needs a second look.
- **Can the rows be like that?** `Rows::add()` fills what you leave out. A total of 0 or a state that the application never writes proves nothing.
- **Can these processes run together?** Two requests of one user can: a double click, two tabs, a client that tries again. With PHP's file sessions,
  requests of one session wait for each other, though only while the session is open. That is luck, and not a guarantee: the API, the mobile app and the workers do not share it.

Then show it in the application. Two terminals, or a `sleep()` at the gap, are often enough:

```php
$coupon = Coupon::findOrFail($id);
sleep(5); // here the other request runs
if ($coupon->used >= $coupon->limit) {
```

## The other results

**"No error found"** covers the processes, rows and crashes of the scenario, in every order. A report that starts with a *warning* that a process threw in
every order means that the scenario never saw the work happen: look at the exceptions below it, usually a missing row or setting.

**An `Error` or a warning of PHP** (exit code 14), such as `Call to a member function getUser() on null`, mostly means that the rows are
incomplete: the line shows which relation your code expected. It can be a real bug as well, when the row may be deleted meanwhile.

**"Processes that wait for ever"** (exit code 11) is a lock that nobody gives back.

**`#[Eventually]`** (exit code 13) shows a run that ends, or a loop that goes round, without the property ever being true.

**"The search was cut short"** (exit code 2) means that nothing was found in the part that was searched. Make the scenario smaller: fewer
processes, fewer rows, or a fake for the part that does not matter.

## When you change the code

Run the same scenario again, and then try to break the fix. Is there still an error with `--crashes 1`? With a third process? Does the fixed code still do
its work? A method that always throws has no race either, so add an `#[AtEnd]` that asks for the order, the mail or the payment.
