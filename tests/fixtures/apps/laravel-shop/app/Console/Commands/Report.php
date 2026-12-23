<?php
namespace App\Console\Commands;
use App\Models\{Order, Product};
use Illuminate\Console\Command;
class Report extends Command
{
    protected $signature = 'shop:report {--since= : A date} {--table}';
    protected $description = 'What was sold';
    public function handle(): int
    {
        $orders = Order::when($this->option('since'), fn ($query, $since) => $query->where('created_at', '>=', $since))->get();
        if ($this->option('table')) { $this->table(['Id', 'Total'], $orders->map->only(['id', 'total'])); return self::SUCCESS; }
        $this->line("Orders: {$orders->count()}, total {$orders->sum('total')}");
        $this->components->info('Done');
        if ($orders->isEmpty()) { $this->error('Nothing'); return self::FAILURE; }
        return self::SUCCESS;
    }
}
