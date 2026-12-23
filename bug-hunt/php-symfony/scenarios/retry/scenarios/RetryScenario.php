<?php
namespace Scen;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

final class Signup { public function __construct(public int $user) {} }

#[AsMessageHandler(priority: 10)]
final class SendWelcomeMail
{
    public function __invoke(Signup $m): void { Model::record('mails', $m->user); }
}

#[AsMessageHandler(priority: 0)]
final class CreateCrmContact
{
    public function __invoke(Signup $m): void { Model::mayThrow(new \RuntimeException('CRM is down')); }
}

/** Two handlers for one message; the second fails now and then, so the message is retried. */
#[Scenario(workers: 1)]
final class RetryScenario
{
    #[Process]
    public function signup(MessageBusInterface $bus): void { $bus->dispatch(new Signup(7)); }

    // Real: the retried envelope carries the HandledStamp of SendWelcomeMail, and HandleMessageMiddleware skips handlers that have one.
    #[Invariant]
    public function oneWelcomeMail(): bool { return count(Model::recorded('mails')) <= 1; }
}
