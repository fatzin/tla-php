<?php
namespace App\MessageHandler;
use App\Entity\Purchase; use App\Message\OrderPlaced;
use Doctrine\ORM\EntityManagerInterface; use Symfony\Component\Mailer\MailerInterface; use Symfony\Component\Messenger\Attribute\AsMessageHandler; use Symfony\Component\Mime\Email;
#[AsMessageHandler] final class PlaceOrder
{
    public function __construct(private EntityManagerInterface $em, private MailerInterface $mailer) {}
    public function __invoke(OrderPlaced $m): void
    {
        $order = $this->em->find(Purchase::class, $m->id);
        if ($order->status !== 'new') { return; }
        $order->status = 'paid'; $this->em->flush();
        $this->mailer->send((new Email())->to($order->email)->subject("Order {$order->id}")->text('Thank you'));
    }
}
