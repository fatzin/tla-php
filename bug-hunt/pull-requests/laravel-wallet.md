# bavix/laravel-wallet

- Branch to send it to: `master`
- Title: `Save the balance after a refused withdraw in a transaction`
- Change: [laravel-wallet.patch](laravel-wallet.patch)

## How it was found

Reading showed that a lock taken inside a transaction is only released for wallets whose balance changed. [WalletPaymentScenario](../more-frameworks/WalletPaymentScenario.php)
then sends one request to a Laravel application with the real package. `tla php` finds a balance that is not the sum of the transactions in 9 steps, and with the change it
ends in "No error found". The same happens with PHP and SQLite.

The mistake was reported before, in [#1139](https://github.com/bavix/laravel-wallet/issues/1139). The change of 12.1.1 fixed one of the two ways to it, the unconfirmed
transaction. The other one, the refused withdraw, is still there in 12.1.3.

## Text

#1139 describes two ways to lose a balance change. 12.1.1 fixed the unconfirmed operation, but a withdraw that is refused inside a transaction still does it, with the default settings:

```php
$wallet->deposit(1000);

try {
    DB::transaction(fn () => $wallet->withdraw(5000));
} catch (InsufficientFunds) {
}

$wallet->withdraw(300); // within wallet.lock.seconds

$wallet->refresh()->getRawOriginal('balance'); // 1000, expected 700
```

The row of the withdraw is saved, `wallets.balance` is not. The next request reads 1000 and lets the user spend the money again.

The refused withdraw never reaches `RegulatorService::increase()`, so `releases()` does not know the wallet, and it stays marked as blocked. `AtomicService::blocks()` then calls the callback without a transaction, and the balance is only written when a transaction commits.

With this change `AtomicService::blocks()` starts a transaction in that case too. Inside a transaction nothing changes, because `DatabaseService::transaction()` then calls the callback directly. It also fixes a withdraw inside `LockServiceInterface::block()` without a transaction, which lost the balance in the same way. Both have a test that fails without the change.

Not changed: after a refused withdraw the lock itself is still held until `wallet.lock.seconds` have passed, so other processes wait that long.

[TLA-PHP](https://github.com/fatzin/tla-php), a model checker for PHP, shows it on this package in nine steps: [the scenario](https://github.com/fatzin/tla-php/blob/main/bug-hunt/pull-requests/laravel-wallet.md).
