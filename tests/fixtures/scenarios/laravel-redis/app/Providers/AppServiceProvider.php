<?php

namespace App\Providers;

use App\Models\Show;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);
        Gate::define('export', fn (User $user, string $format) => $format === 'csv');
        Show::creating(function (Show $show): void {
            $show->title = trim($show->title);
        });
    }
}
