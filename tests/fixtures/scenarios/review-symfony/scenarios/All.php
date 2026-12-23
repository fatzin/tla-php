<?php
namespace Scenarios;
use App\Entity\{Invoice, Stock}; use App\Message\{PayInvoice, PayInvoiceSafely}; use App\Service\{Card, Shop};
use Doctrine\ORM\EntityManagerInterface; use Symfony\Component\Messenger\MessageBusInterface;
use TlaPhp\Php\Attribute\{AtEnd, Bind, Invariant, Process, Scenario}; use TlaPhp\Php\Model;
class FakeCard implements Card {
    public function charge(int $id, ?string $key = null): void { if ($key === null || !in_array($key, Model::recorded('keys'), true)) { Model::record('charges', $id); if ($key !== null) { Model::record('keys', $key); } } }
}
abstract class Sell {
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Stock(1)); $em->persist(new Invoice()); $em->flush(); }
    #[Process(times: 2)] public function buy(Shop $shop): void { try { $this->way($shop); } catch (\DomainException) { return; } Model::record('sold', 1); }
    #[Invariant] public function once(): bool { return count(Model::recorded('sold')) <= 1; }
    abstract protected function way(Shop $shop): void;
}
#[Scenario] class Plain extends Sell { protected function way(Shop $shop): void { $shop->plain(); } }
#[Scenario] class Locked extends Sell { protected function way(Shop $shop): void { $shop->locked(); } }
#[Scenario] class Versioned extends Sell { protected function way(Shop $shop): void { $shop->versioned(); } }
abstract class Pay {
    #[AtEnd] public function paid(EntityManagerInterface $em): bool { $i = $em->find(Invoice::class, 1); return $i === null || $i->isPaid(); }
    #[Invariant] public function chargedOnce(): bool { return count(Model::recorded('charges')) <= 1; }
}
#[Scenario, Bind(Card::class, FakeCard::class)] class Inside extends Pay { #[Process] public function go(Shop $s): void { $s->dispatchInside(); } }
#[Scenario, Bind(Card::class, FakeCard::class)] class After extends Pay { #[Process] public function go(Shop $s): void { $s->dispatchAfter(); } }
#[Scenario(crashes: 1), Bind(Card::class, FakeCard::class)] class AfterCrash extends After { }
#[Scenario(redeliveries: 1, workers: 2), Bind(Card::class, FakeCard::class)] class Twice extends Pay {
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Invoice()); $em->flush(); }
    #[Process] public function go(MessageBusInterface $bus): void { $bus->dispatch(new PayInvoice(1)); }
}
#[Scenario(redeliveries: 1, workers: 2), Bind(Card::class, FakeCard::class)] class TwiceSafely extends Pay {
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Invoice()); $em->flush(); }
    #[Process] public function go(MessageBusInterface $bus): void { $bus->dispatch(new PayInvoiceSafely(1)); }
}
