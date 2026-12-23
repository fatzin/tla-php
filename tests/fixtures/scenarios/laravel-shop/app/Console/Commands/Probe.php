<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Prints what it was given. */
class Probe extends Command
{
    protected $signature = 'shop:probe
        {id : what to look at}
        {size?}
        {color=red : with a default}
        {rest?* : everything else}
        {--F|force : without asking}
        {--days=30 : after how many days}
        {--name= : has a value}
        {--tag=* : many}';

    protected $description = 'Prints what it was given';

    protected $aliases = ['probe'];

    public function handle(): int
    {
        $this->info(json_encode(['arguments' => array_diff_key($this->arguments(), ['command' => 1]), 'command' => $this->argument('command')]));
        $this->line(json_encode(['force' => $this->option('force'), 'days' => $this->option('days'), 'name' => $this->option('name'), 'tag' => $this->option('tag')]));
        $this->warn('careful');
        $this->newLine();
        $this->alert('Look');
        $this->line('<comment>styled</comment> text');
        if ($this->argument('id') === 'fail') {
            $this->fail('It is wrong');
        }

        return $this->option('force') ? self::INVALID : self::SUCCESS;
    }
}
