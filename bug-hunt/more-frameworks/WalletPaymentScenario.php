<?php

declare(strict_types=1);

use App\Models\User;
use TlaPhp\Php\App;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;
use TlaPhp\Php\Rows;

/**
 * bavix/laravel-wallet 12.1.3 in a Laravel application, whose User implements Wallet and uses HasWallet, with this route:
 *
 *     Route::post('/pay', function () {
 *         $user = User::first();
 *         try {
 *             DB::transaction(fn () => $user->withdraw(150));
 *         } catch (InsufficientFunds) {
 *             $user->withdraw(80); // what there is
 *         }
 *         return 'paid';
 *     });
 *
 * Run it in that application: vendor/bin/tla php WalletPaymentScenario.php
 */
#[Scenario]
final class WalletPaymentScenario
{
    private int|string $user;

    public function setUp(): void
    {
        $this->user = Rows::add(User::class);
        User::first()->deposit(100);
    }

    #[Process]
    public function pay(App $app): void
    {
        $app->as($this->user)->post('/pay');
    }

    #[AtEnd]
    public function balanceIsTheSum(): bool
    {
        return (int) Model::rows('wallets')[0]['balance'] === array_sum(array_column(Model::rows('transactions'), 'amount'));
    }
}
