<?php
namespace App\Service;
use App\Entity\{Invoice, Stock}; use App\Message\PayInvoice; use Doctrine\DBAL\LockMode; use Doctrine\ORM\EntityManagerInterface; use Symfony\Component\Messenger\MessageBusInterface;
final class Shop
{
    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus) {}
    public function plain(): void { $this->em->find(Stock::class, 1)->take(); $this->em->flush(); }
    public function locked(): void {
        $this->em->wrapInTransaction(function (): void { $this->em->find(Stock::class, 1, LockMode::PESSIMISTIC_WRITE)->take(); });
    }
    public function versioned(): void { $i = $this->em->find(Invoice::class, 1); if ($i->seats() < 1) { throw new \DomainException('full'); } $i->take(); $this->em->flush(); }
    public function dispatchInside(): void {
        $this->em->wrapInTransaction(function (): void { $i = new Invoice(); $this->em->persist($i); $this->em->flush(); $this->bus->dispatch(new PayInvoice($i->getId())); });
    }
    public function dispatchAfter(): void { $i = new Invoice(); $this->em->persist($i); $this->em->flush(); $this->bus->dispatch(new PayInvoice($i->getId())); }
}
