<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Artisan;

/** Runs once at a time, and calls another command. */
class CloseDay extends Command implements Isolatable
{
    protected $signature = 'shop:close-day {--again : tries to run itself}';

    public function handle()
    {
        $this->line('closing');
        if ($this->option('again')) {
            $this->line('inner ' . Artisan::call('shop:close-day', ['--isolated' => 5]));
        }
        $this->withProgressBar([1, 2], fn ($one) => null);
        $this->call('shop:probe', ['id' => 3]);
        $this->callSilently('shop:probe', ['id' => 4]);
    }
}
