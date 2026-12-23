<?php

namespace Scenarios;

use App\Entity\Booking;
use App\Entity\Room;
use App\Repository\RoomRepository;
use App\Service\BookingService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Two guests want the last two seats of a room. */
#[Scenario]
class BookingScenario
{
    public function setUp(EntityManagerInterface $em): void
    {
        $em->persist(new Room('Blue', 2));
        $em->flush();
    }

    public function boot(\TlaPhp\Php\Container $container): void
    {
        $container->instance(HttpClientInterface::class, new MockHttpClient(fn () => new JsonMockResponse(['ok' => true])));
    }

    #[Process(times: 2)]
    public function book(BookingService $bookings): void
    {
        $bookings->book(1, 'Ana', 2);
    }

    #[Invariant]
    public function noSeatIsSoldTwice(EntityManagerInterface $em): bool
    {
        return (int) $em->createQuery('SELECT COALESCE(SUM(b.seats), 0) FROM App\Entity\Booking b')->getSingleScalarResult() <= 2;
    }
}

/** Doctrine's lock() does not read the row again. */
#[Scenario]
class BookingLockedLateScenario extends BookingScenario
{
    #[Process(times: 2)]
    public function book(BookingService $bookings): void
    {
        $bookings->bookLockedLate(1, 'Ana', 2);
    }
}

#[Scenario]
class BookingLockedScenario extends BookingScenario
{
    #[Process(times: 2)]
    public function book(BookingService $bookings): void
    {
        $bookings->bookLocked(1, 'Ana', 2);
    }
}
