<?php
namespace App\MessageHandler;
use App\Entity\Purchase; use App\Message\Fails; use Doctrine\ORM\EntityManagerInterface; use Symfony\Component\Messenger\Attribute\AsMessageHandler;
#[AsMessageHandler] final class FailsHandler
{
    public function __construct(private EntityManagerInterface $em) {}
    public function __invoke(Fails $m): void { $order = $this->em->find(Purchase::class, $m->id); $order->amount++; $this->em->flush(); throw new \RuntimeException('no luck'); }
}
