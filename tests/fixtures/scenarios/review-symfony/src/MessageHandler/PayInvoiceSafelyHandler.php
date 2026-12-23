<?php
namespace App\MessageHandler;
use App\Entity\Invoice; use App\Message\PayInvoiceSafely; use App\Service\Card;
use Doctrine\ORM\EntityManagerInterface; use Symfony\Component\Messenger\Attribute\AsMessageHandler;
#[AsMessageHandler]
final class PayInvoiceSafelyHandler
{
    public function __construct(private EntityManagerInterface $em, private Card $card) {}
    public function __invoke(PayInvoiceSafely $m): void
    {
        $i = $this->em->find(Invoice::class, $m->id);
        if ($i === null || $i->isPaid()) { return; }
        $this->card->charge($m->id, 'invoice-' . $m->id);
        $i->pay();
        $this->em->flush();
    }
}
