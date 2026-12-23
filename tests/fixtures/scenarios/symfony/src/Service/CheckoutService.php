<?php

namespace App\Service;

use App\Entity\Booking;
use App\Entity\Room;
use App\Message\ChargeBooking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class CheckoutService
{
    public function __construct(private EntityManagerInterface $em, private MessageBusInterface $bus)
    {
    }

    /** The message is sent before the transaction commits. */
    public function dispatchInside(int $roomId): void
    {
        $this->em->wrapInTransaction(function (EntityManagerInterface $em) use ($roomId): void {
            $booking = $em->find(Room::class, $roomId)->book('Ana', 1);
            $em->flush();
            $this->bus->dispatch(new ChargeBooking($booking->getId()));
        });
    }

    public function dispatchAfter(int $roomId): void
    {
        $booking = $this->em->wrapInTransaction(fn (EntityManagerInterface $em): Booking => $em->find(Room::class, $roomId)->book('Ana', 1));
        $this->bus->dispatch(new ChargeBooking($booking->getId()));
    }
}
