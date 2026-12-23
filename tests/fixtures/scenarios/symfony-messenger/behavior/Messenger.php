<?php

declare(strict_types=1);

namespace App;

use App\Message\Alone;
use App\Message\Asked;
use App\Message\Both;
use App\Message\ByClass;
use App\Message\Capped;
use App\Message\Child;
use App\Message\EitherOne;
use App\Message\EitherTwo;
use App\Message\Filtered;
use App\Message\Many;
use App\Message\Nobody;
use App\Message\Retried;
use App\Message\Twice;
use App\Service\Ask;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// What the real Messenger does with routing, handlers and retries; each AtEnd holds on the real classes.

/** A message goes to every transport its types and its stamp name. */
#[Scenario(workers: 0)]
final class RoutedToSeveral
{
    #[Process]
    public function send(MessageBusInterface $bus): void
    {
        $bus->dispatch(new Both());
        $bus->dispatch(new ByClass());
        $bus->dispatch(new Both(), [new TransportNamesStamp(['audit', 'async'])]);
    }

    #[AtEnd]
    public function everyTransportHasIt(): bool
    {
        $waiting = Model::waiting();
        sort($waiting);

        return $waiting === ['Both', 'Both', 'Both', 'Both', 'ByClass', 'ByClass'];
    }
}

#[Scenario]
final class RoutedToSeveralAndHandled
{
    #[Process]
    public function send(MessageBusInterface $bus): void
    {
        $bus->dispatch(new Both());
        $bus->dispatch(new ByClass());
    }

    #[AtEnd]
    public function handledOncePerTransport(): bool
    {
        return Model::recorded('both') === ['handled', 'handled'] && Model::recorded('by class') === ['handled', 'handled'];
    }
}

/** By type first, and the priority only among the handlers of one type. */
#[Scenario]
final class HandlerOrder
{
    #[Process]
    public function send(MessageBusInterface $bus): void
    {
        $bus->dispatch(new Child());
    }

    #[AtEnd]
    public function classThenParentThenInterface(): bool
    {
        return Model::recorded('order') === ['child (priority 0)', 'base (priority 10)', 'interface (priority 5)'];
    }
}

/** A handler of a transport, of two classes, and of any. */
#[Scenario]
final class HandlerChoices
{
    #[Process]
    public function send(MessageBusInterface $bus): void
    {
        $bus->dispatch(new Filtered());
        $bus->dispatch(new EitherOne());
        $bus->dispatch(new EitherTwo());
    }

    #[AtEnd]
    public function onlyThoseOfTheTransport(): bool
    {
        return Model::recorded('filtered') === ['any', 'from async'] && Model::recorded('either') === ['EitherOne', 'EitherTwo'];
    }
}

/** The ceiling for the delay of a retry, and a handler that says how long to wait. */
#[Scenario]
final class RetryDelays
{
    #[Process]
    public function send(MessageBusInterface $bus): void
    {
        $bus->dispatch(new Capped());
        $bus->dispatch(new Asked());
    }

    #[AtEnd]
    public function delays(): bool
    {
        return Model::recorded('capped') === [0, 1, 4, 9, 14, 19] && Model::recorded('asked') === [0, 7, 14, 21, 28];
    }
}

/** An ordinary failure before a recoverable one: the strategy decides, and it gives up. */
#[Scenario]
final class RetryDecision
{
    #[Process]
    public function send(MessageBusInterface $bus): void
    {
        $bus->dispatch(new Retried());
    }

    #[AtEnd]
    public function fourTriesOfBothHandlers(): bool
    {
        return count(Model::recorded('retried')) === 8 && Model::waiting() === [];
    }
}

/** What dispatch() throws and returns when the handlers run at once. */
#[Scenario(workers: 0)]
final class Synchronously
{
    #[Process]
    public function send(MessageBusInterface $bus, Ask $ask): void
    {
        try {
            $bus->dispatch(new Many());
        } catch (HandlerFailedException $error) {
            Model::record('failed', [$error->getMessage(), $error->getCode(), $error->getPrevious()::class, array_map(fn ($one) => $one::class, array_values($error->getWrappedExceptions())), count($error->getWrappedExceptions(\LogicException::class)), count($error->getEnvelope()->all(HandledStamp::class))]);
        }
        try {
            $bus->dispatch(new Alone());
        } catch (HandlerFailedException $error) {
            Model::record('failed', [$error->getMessage(), $error->getCode(), $error->getPrevious()::class]);
        }
        try {
            $bus->dispatch(new Nobody());
        } catch (NoHandlerForMessageException $error) {
            Model::record('failed', $error->getMessage());
        }
        try {
            $ask->ask(new Twice());
        } catch (LogicException $error) {
            Model::record('failed', $error->getMessage());
        }
        $envelope = $bus->dispatch(new Twice());
        Model::record('stamps', [$envelope->last(BusNameStamp::class)->getBusName(), array_map(fn ($stamp) => $stamp->getResult(), $envelope->all(HandledStamp::class)), array_map(fn ($stamp) => $stamp->getHandlerName(), $envelope->all(HandledStamp::class))]);
        $sent = $bus->dispatch(new EitherOne())->last(SentStamp::class);
        Model::record('stamps', [$sent->getSenderClass(), $sent->getSenderAlias()]);
    }

    #[AtEnd]
    public function asTheRealOnesDo(): bool
    {
        return Model::recorded('failed') === [
            ['Handling "App\Message\Many" failed: 2 handlers failed. First failure is: first', 7, \RuntimeException::class, [\RuntimeException::class, \LogicException::class], 1, 1],
            ['Handling "App\Message\Alone" failed: stop', 3, UnrecoverableMessageHandlingException::class],
            'No handler for message "App\Message\Nobody".',
            'Message of type "App\Message\Twice" was handled multiple times. Only one handler is expected when using "App\Service\Ask::handle()", got 2: "App\MessageHandler\TwiceA::__invoke", "App\MessageHandler\TwiceB::__invoke".',
        ] && Model::recorded('many') === ['fine', 'fails', 'also fails']
            && Model::recorded('stamps') === [['messenger.bus.default', [1, 2], ['App\MessageHandler\TwiceA::__invoke', 'App\MessageHandler\TwiceB::__invoke']], ['Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport', 'audit']];
    }
}
