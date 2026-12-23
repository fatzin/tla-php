<?php

declare(strict_types=1);

namespace App\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class ExpireOrdersCommand extends Command
{
    public static function defaultName(): string
    {
        return 'orders expire';
    }

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser->addArgument('day', ['required' => true, 'help' => 'Those before this day'])->addOption('dry-run', ['boolean' => true, 'help' => 'Only says which']);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $orders = $this->fetchTable('Orders');
        foreach ($orders->find('inState', state: 'open')->where(['created_at <' => $args->getArgument('day')])->all() as $order) {
            if (!$args->getOption('dry-run')) {
                $orders->deleteOrFail($order);
            }
            $io->success("Order {$order->id} of {$order->total} expired");
        }
        return static::CODE_SUCCESS;
    }
}
