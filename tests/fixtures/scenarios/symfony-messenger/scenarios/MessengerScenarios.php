<?php

declare(strict_types=1);

namespace App;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** Handled at once. What its handlers send with the stamp waits for the end of the outermost dispatch. */
final class PlaceOrder { public function __construct(public bool $fails) {} }
final class OrderPlaced {}
final class SendReceipt { public function __construct(public bool $fails = false) {} }

#[AsMessageHandler]
final class PlaceOrderHandler
{
    public function __construct(private MessageBusInterface $bus) {}

    public function __invoke(PlaceOrder $message): void
    {
        Model::record('log', 'order');
        $this->bus->dispatch(new OrderPlaced());
        Model::record('log', 'order done');
        if ($message->fails) {
            throw new \RuntimeException('Declined');
        }
    }
}

#[AsMessageHandler]
final class OrderPlacedHandler
{
    public function __construct(private MessageBusInterface $bus) {}

    public function __invoke(OrderPlaced $message): void
    {
        $this->bus->dispatch(new SendReceipt(true), [new DispatchAfterCurrentBusStamp()]);
        $this->bus->dispatch(new SendReceipt(), [new DispatchAfterCurrentBusStamp()]);
        Model::record('log', 'placed');
    }
}

#[AsMessageHandler]
final class SendReceiptHandler
{
    public function __invoke(SendReceipt $message): void
    {
        Model::record('log', 'receipt');
        if ($message->fails) {
            throw new \RuntimeException('No mail server');
        }
    }
}

#[Scenario]
final class AfterCurrentBusScenario
{
    #[Process]
    public function place(MessageBusInterface $bus): void
    {
        try {
            $bus->dispatch(new PlaceOrder(false));
        } catch (DelayedMessageHandlingException $error) {
            Model::record('log', count($error->getWrappedExceptions()) . ' failed');
        }
    }

    #[AtEnd]
    public function receiptsWaitForTheOutermostDispatch(): bool
    {
        return Model::recorded('log') === ['order', 'placed', 'order done', 'receipt', 'receipt', '1 failed'];
    }
}

#[Scenario]
final class DroppedScenario
{
    #[Process]
    public function place(MessageBusInterface $bus): void
    {
        try {
            $bus->dispatch(new PlaceOrder(true));
        } catch (HandlerFailedException) {
        }
        // Nothing of the first dispatch is left for the next one.
        $bus->dispatch(new SendReceipt(), [new DispatchAfterCurrentBusStamp()]);
    }

    #[AtEnd]
    public function noReceiptForAFailedOrder(): bool
    {
        return Model::recorded('log') === ['order', 'placed', 'order done', 'receipt'];
    }
}

#[AsMessageHandler(priority: 1)]
final class SendWelcomeMail
{
    public function __invoke(UserRegistered $message): void { Model::record('mails', 1); }
}

#[AsMessageHandler]
final class CreateContact
{
    public function __invoke(UserRegistered $message): void
    {
        Model::record('tries', 1);
        Model::mayThrow(new \RuntimeException('The other system is down'));
    }
}

#[Scenario(workers: 1)]
final class RetryScenario
{
    #[Process]
    public function register(MessageBusInterface $bus): void { $bus->dispatch(new UserRegistered()); }

    #[AtEnd]
    public function oneMailAndUpToThreeTries(): bool
    {
        return count(Model::recorded('mails')) === 1 && count(Model::recorded('tries')) <= 3;
    }
}

#[AsMessageHandler(priority: 1)]
final class QueueReceipt
{
    public function __construct(private MessageBusInterface $bus) {}

    public function __invoke(OrderPaid $message): void
    {
        Model::record('runs', 1);
        $this->bus->dispatch(new SendReceipt(), [new DispatchAfterCurrentBusStamp()]);
    }
}

#[AsMessageHandler]
final class FailOnce
{
    public function __invoke(OrderPaid $message): void
    {
        if (count(Model::recorded('runs')) < 2) {
            throw new \RuntimeException('Not yet');
        }
    }
}

/** The failure drops the receipt, so the retry runs the handler that succeeded too. */
#[Scenario(workers: 1)]
final class RetryAfterDropScenario
{
    #[Process]
    public function pay(MessageBusInterface $bus): void { $bus->dispatch(new OrderPaid()); }

    #[AtEnd]
    public function theReceiptIsSentOnce(): bool
    {
        return Model::recorded('log') === ['receipt'] && count(Model::recorded('runs')) === 2;
    }
}

#[Scenario]
final class CacheScenario
{
    #[Process]
    public function fetch(CacheInterface $cache): void
    {
        $compute = static function (ItemInterface $item, bool &$save): int {
            Model::record('computed', 1);
            $save = count(Model::recorded('computed')) > 1;
            return count(Model::recorded('computed'));
        };
        foreach ([null, null, null, INF] as $beta) {
            Model::record('got', $cache->get('rates', $compute, $beta));
        }
    }

    #[AtEnd]
    public function keepsOnlyWhatMayBeSaved(): bool
    {
        return Model::recorded('got') === [1, 2, 2, 3];
    }
}
