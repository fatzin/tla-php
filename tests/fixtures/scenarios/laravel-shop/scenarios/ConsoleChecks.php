<?php

namespace Scenarios;

use App\Console\Commands\CloseDay;
use App\Console\Commands\Probe;
use Illuminate\Support\Facades\Artisan;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// Each check runs in Laravel too; what it answers there is in answers/ConsoleChecks.json. A progress bar prints nothing here, so no output with one is compared.

#[Scenario]
final class ConsoleCalls
{
    #[Process]
    public function run(): void
    {
        $call = fn (...$arguments) => [Artisan::call(...$arguments), Artisan::output()];
        $seen = [
            'by name' => $call('shop:probe', ['id' => 7]),
            'by class' => $call(Probe::class, ['id' => 7, 'size' => 'L', '--force' => true, '--days' => 3, '--tag' => ['a', 'b']]),
            'by alias' => $call('probe', ['id' => 1, 'rest' => ['x', 'y'], '--name' => 'Ana']),
            'as a text' => $call('shop:probe 7 L blue one two --force --days=3 --tag=a --tag=b --name="Ana Maria"'),
            'fails' => $call('shop:probe', ['id' => 'fail']),
        ];
        foreach (['no id' => [Probe::class], 'an option too many' => [Probe::class, ['id' => 1, '--no' => 1]], 'an argument too many' => [Probe::class, ['id' => 1, 'no' => 1]]] as $name => $arguments) {
            $seen[$name] = H::m(fn () => Artisan::call(...$arguments));
        }
        H::answer($seen);
    }
}

#[Scenario]
final class ConsoleIsolated
{
    #[Process]
    public function run(): void
    {
        H::answer([
            'alone' => Artisan::call(CloseDay::class, ['--isolated' => true]),
            'inside of itself' => Artisan::call(CloseDay::class, ['--isolated' => true, '--again' => true]),
            'lock is free' => \Illuminate\Support\Facades\Cache::lock('framework/command-shop:close-day', 1)->get(),
            'held by another' => [Artisan::call(CloseDay::class, ['--isolated' => 9]), Artisan::output(), Artisan::call(CloseDay::class, ['--isolated' => true])],
            'without the option' => Artisan::call(CloseDay::class),
        ]);
    }
}
