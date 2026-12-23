<?php

declare(strict_types=1);

namespace App;

use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Eventually;
use TlaPhp\Php\Attribute\Fair;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/** A class as applications have them: a value object, an interface, a trait, a parent and exceptions. */
final readonly class Money
{
    public function __construct(#[Range(0, 2)] public int $amount)
    {
        if ($amount < 1) {
            throw new \InvalidArgumentException('Nothing to pay');
        }
    }
}

enum Status: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Canceled = 'canceled';
}

interface Gateway
{
    /** @throws Refused */
    public function charge(Money $price): string;
}

final class Refused extends \RuntimeException
{
}

/** Accepts and refuses in turns. */
final class FakeGateway implements Gateway
{
    private int $calls = 0;

    public function charge(Money $price): string
    {
        $this->calls = ($this->calls + 1) % 2;
        if ($this->calls === 0) {
            throw new Refused("Refused {$price->amount}");
        }

        return "receipt {$price->amount}";
    }
}

trait RecordsEvents
{
    /** @var list<string> */
    protected array $events = [];

    protected function record(string $event): void
    {
        $this->events = [...array_slice($this->events, -1), $event];
    }
}

abstract class Aggregate
{
    use RecordsEvents;

    /** @return list<string> */
    public function getEvents(): array
    {
        return $this->events;
    }
}

final class Subscription extends Aggregate
{
    protected Status $status = Status::Trial;
    private ?string $receipt = null;

    public function __construct(private readonly Gateway $gateway, private readonly Money $price)
    {
    }

    /** Takes the subscription as paid before the gateway has answered. */
    #[Fair(strong: true)]
    public function renew(): void
    {
        if ($this->status === Status::Canceled) {
            throw new \DomainException('It was canceled');
        }
        $this->status = Status::Active;
        try {
            $this->receipt = $this->gateway->charge($this->price);
            $this->record('paid');
        } catch (Refused $error) {
            $this->receipt = null;
            $this->record($error->getMessage());
        } finally {
            $this->events = array_values(array_unique($this->events));
        }
    }

    public function cancel(): void
    {
        $this->status = Status::Canceled;
    }

    #[Invariant]
    public function activeIsPaid(): bool
    {
        return $this->status !== Status::Active || $this->receipt !== null;
    }
}
