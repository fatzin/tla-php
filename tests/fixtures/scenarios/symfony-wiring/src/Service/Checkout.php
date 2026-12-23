<?php

declare(strict_types=1);

namespace App\Service;

use App\Payment\Clock;
use App\Payment\FreeGateway;
use App\Payment\Gateway;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class Checkout
{
    public function __construct(
        private Gateway $gateway,
        private Clock $clock,
        private EventDispatcherInterface $events,
        #[Autowire('%shop.label%!')]
        private string $label,
        #[Autowire(service: FreeGateway::class)]
        private Gateway $other,
        #[Autowire(env: 'int:MAX_RETRIES')]
        private int $times,
    ) {
    }

    /** @return list<mixed> */
    public function describe(): array
    {
        $paid = $this->events->dispatch(new OrderPaid());

        return [$this->gateway->describe(), $this->clock->name(), $this->label, $this->other->describe(), $this->times, $paid->seen];
    }
}
