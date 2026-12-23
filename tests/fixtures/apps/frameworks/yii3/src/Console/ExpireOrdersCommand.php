<?php

declare(strict_types=1);

namespace App\Console;

use App\Shop\OrderRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Yii\Console\ExitCode;

#[AsCommand(name: 'orders:expire', description: 'Cancels the open orders before a day')]
final class ExpireOrdersCommand extends Command
{
    public function __construct(private readonly OrderRepository $orders)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('day', InputArgument::REQUIRED)->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only says which');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach ($this->orders->findOpen($input->getArgument('day')) as $id) {
            $order = $this->orders->find($id);
            $input->getOption('dry-run') || $this->orders->cancel($order);
            $output->writeln(sprintf('Order <info>%d</info> of %.2f expired', $id, $order['total']));
        }
        return ExitCode::OK;
    }
}
