<?php

namespace App\Providers;

use App\Contracts\Gateway;
use App\Contracts\StripeGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Gateway::class, fn ($app) => new StripeGateway(config('shop.key')));
    }

    public function boot(): void
    {
    }
}
