<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Eventually;
use TlaPhp\Php\Attribute\Fair;
use TlaPhp\Php\Attribute\Ignore;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Values;

/** An order whose status is an enum with its own transition rules. */
final class Order
{
    private const array CARRIERS = ['post', 'courier'];

    private OrderStatus $status = OrderStatus::INITIAL;
    private ?OrderStatus $previous = null;
    private ?string $carrier = null;
    /** @var int<0, 2> */
    private int $refunds = 0;

    public function moveTo(OrderStatus $next): self
    {
        if (!$this->status->canBecome($next)) {
            throw new \DomainException("Cannot go from {$this->status->value} to {$next->value}");
        }
        $this->previous = $this->status;
        $this->status = $next;
        $this->refunds += match (true) {
            $next !== OrderStatus::Cancelled => 0,
            $this->previous === OrderStatus::Paid => 1,
            default => 0,
        };
        return $this;
    }

    public function assign(#[Values('post', 'courier', 'drone', null)] ?string $carrier): bool
    {
        if ($this->status->isFinal() || ($carrier !== null && !in_array($carrier, self::CARRIERS, true))) {
            return false;
        }
        $this->carrier = $carrier;
        return true;
    }

    #[Fair]
    public function ship(): string
    {
        $carrier = $this->carrier ?? throw new \LogicException('No carrier');
        $this->moveTo(OrderStatus::Shipped);
        return $carrier;
    }

    public function statusCode(): string
    {
        return $this->status->value;
    }

    #[Ignore('formats a text')]
    public function describe(): string
    {
        return sprintf('%s by %s', $this->status->value, $this->carrier ?? 'nobody');
    }

    #[Invariant]
    public function shippedOrdersHaveACarrier(): bool
    {
        return $this->status !== OrderStatus::Shipped || $this->previous === OrderStatus::Paid;
    }

    #[Eventually]
    private function isDone(): bool
    {
        return $this->status->isFinal();
    }
}
