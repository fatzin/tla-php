<?php

namespace Scenarios;

use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Entity\Room;
use App\Service\CheckoutService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Container;
use TlaPhp\Php\Model;

/** The handler can run before the booking is there. */
#[Scenario]
class ChargeScenario
{
    public function setUp(EntityManagerInterface $em): void
    {
        $em->persist(new Room('Blue', 5));
        $em->flush();
    }

    public function boot(Container $container): void
    {
        $container->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url, array $options) {
            Model::record('charges', $options['json']['booking']);

            return new JsonMockResponse(['ok' => true]);
        }));
    }

    #[Process]
    public function checkout(CheckoutService $checkout): void
    {
        $checkout->dispatchInside(1);
    }

    #[AtEnd]
    public function everyBookingIsPaidOnce(EntityManagerInterface $em): bool
    {
        return $em->getRepository(Booking::class)->count(['status' => BookingStatus::Paid]) === 1 && Model::recorded('charges') === [1];
    }
}

#[Scenario]
class ChargeAfterScenario extends ChargeScenario
{
    #[Process]
    public function checkout(CheckoutService $checkout): void
    {
        $checkout->dispatchAfter(1);
    }
}

/** The same with a worker that dies between the charge and the flush. */
#[Scenario(crashes: 1)]
class ChargeCrashScenario extends ChargeScenario
{
    #[Process]
    public function checkout(CheckoutService $checkout): void
    {
        $checkout->dispatchAfter(1);
    }

    #[AtEnd]
    public function everyBookingIsPaidOnce(EntityManagerInterface $em): bool
    {
        return count(Model::recorded('charges')) <= 1;
    }
}
