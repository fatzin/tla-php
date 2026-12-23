<?php

namespace App\MessageHandler;

use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Message\ChargeBooking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsMessageHandler]
final class ChargeBookingHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly HttpClientInterface $client,
    ) {
    }

    public function __invoke(ChargeBooking $message): void
    {
        $booking = $this->em->find(Booking::class, $message->bookingId);
        if ($booking === null) {
            throw new UnrecoverableMessageHandlingException("There is no booking {$message->bookingId}");
        }
        if ($booking->getStatus() === BookingStatus::Paid) {
            return;
        }

        $this->client->request('POST', 'https://pay.example.com/charges', [
            'json' => ['booking' => $booking->getId(), 'amount' => $booking->getSeats() * 10],
        ])->toArray();

        $booking->markPaid();
        $this->em->flush();
    }
}
