<?php

namespace App\Service;

use App\Entity\Booking;
use App\Entity\Room;
use App\Message\ChargeBooking;
use App\Repository\RoomRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class BookingService
{
    public function __construct(
        private EntityManagerInterface $em,
        private RoomRepository $rooms,
        private MessageBusInterface $bus,
    ) {
    }

    /** Reads, decides and writes with nothing that keeps others out. */
    public function book(int $roomId, string $guest, int $seats): Booking
    {
        $room = $this->rooms->find($roomId) ?? throw new \DomainException('No such room');
        $booking = $room->book($guest, $seats);
        $this->em->flush();
        $this->bus->dispatch(new ChargeBooking($booking->getId()));

        return $booking;
    }

    /** Takes the lock after the room was read: the seats it decides with are the old ones. */
    public function bookLockedLate(int $roomId, string $guest, int $seats): Booking
    {
        return $this->em->wrapInTransaction(function () use ($roomId, $guest, $seats) {
            $room = $this->rooms->find($roomId);
            $this->em->lock($room, LockMode::PESSIMISTIC_WRITE);

            return $room->book($guest, $seats);
        });
    }

    /** Reads the room with its lock. */
    public function bookLocked(int $roomId, string $guest, int $seats): Booking
    {
        return $this->em->wrapInTransaction(function () use ($roomId, $guest, $seats) {
            $room = $this->em->find(Room::class, $roomId, LockMode::PESSIMISTIC_WRITE);

            return $room->book($guest, $seats);
        });
    }
}
