<?php
namespace Scen;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

#[ORM\Entity]
class Purchase
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\Column]
    private bool $paid = false;

    public function getId(): ?int { return $this->id; }
}

final class PlaceOrder { public function __construct(public bool $declined) {} }
final class OrderPlaced { public function __construct(public int $id) {} }
final class SendReceipt { public function __construct(public int $id) {} }

#[AsMessageHandler]
final class PlaceOrderDirectHandler
{
    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus) {}

    public function __invoke(PlaceOrder $m): void
    {
        $purchase = new Purchase();
        $this->em->persist($purchase);
        $this->em->flush();
        $this->bus->dispatch(new SendReceipt($purchase->getId()), [new DispatchAfterCurrentBusStamp()]);
        if ($m->declined) {
            throw new \RuntimeException('card declined');
        }
    }
}

/** Reacts to the order with a receipt that must only go out once the order is committed. */
#[AsMessageHandler]
final class OrderPlacedHandler
{
    public function __construct(private MessageBusInterface $bus) {}

    public function __invoke(OrderPlaced $m): void
    {
        $this->bus->dispatch(new SendReceipt($m->id), [new DispatchAfterCurrentBusStamp()]);
    }
}

#[AsMessageHandler]
final class SendReceiptHandler
{
    public function __invoke(SendReceipt $m): void
    {
        Model::record('receipts', $m->id);
    }
}

#[Scenario]
final class DirectReceiptScenario
{
    #[Process]
    public function place(MessageBusInterface $bus): void
    {
        try {
            $bus->dispatch(new PlaceOrder(true));
        } catch (\Throwable) {
        }
    }

    // Real: the root dispatch failed, so Symfony drops what was queued after it (DispatchAfterCurrentBusMiddleware, "truncate(null)").
    #[Invariant]
    public function noReceiptForADeclinedOrder(): bool
    {
        return count(Model::recorded('receipts')) === 0;
    }
}
