<?php

namespace Behavior;

use App\EventListener\Booked;
use App\Message\Ping;
use App\Message\Question;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Bind;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

#[Scenario]
#[Bind('$adminEmail', 'admin@example.com')]
class Components
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    #[Process]
    public function run(MessageBusInterface $bus, LockFactory $locks, CacheInterface $cache, EventDispatcherInterface $events, ClockInterface $clock, MailerInterface $mailer, LoggerInterface $logger, string $adminEmail): void
    {
        $this->same('admin@example.com', $adminEmail, 'parameter');
        $logger->info('starting');

        // Messenger
        $this->same(42, $bus->dispatch(new Question())->last(HandledStamp::class)->getResult(), 'a message without a transport is handled at once');
        $bus->dispatch(new Ping('ok'));
        $bus->dispatch(new Ping('final'));
        $bus->dispatch(new Ping('bad'), [new DelayStamp(60000)]);

        // Lock
        $first = $locks->createLock('report', 10);
        $second = $locks->createLock('report', 10);
        $this->same([true, false], [$first->acquire(), $second->acquire()], 'lock');
        $first->release();
        $this->same(true, $second->acquire(true), 'after release');
        $this->same([false, true], [$first->isAcquired(), $second->isAcquired()], 'isAcquired');
        $second->release();

        // Cache
        $calls = 0;
        $compute = function (ItemInterface $item) use (&$calls) {
            $item->expiresAfter(60);

            return ++$calls;
        };
        $this->same([1, 1], [$cache->get('n', $compute), $cache->get('n', $compute)], 'cache');
        $cache->delete('n');
        $this->same(2, $cache->get('n', $compute), 'deleted');

        // Events: subscribers with a higher priority first
        $events->dispatch(new Booked(7));
        $this->same(['subscriber 7', 'listener 7'], Model::recorded('heard'), 'events');

        // Others
        $this->same('2026-01-01', $clock->now()->format('Y-m-d'), 'clock');
        $this->same(true, Uuid::isValid((string) Uuid::v4()), 'uuid');
        $request = Request::create('/bookings?x=1', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"seats": 2}');
        $this->same(2, $request->getPayload()->getInt('seats'), 'payload');
        $this->same('application/json', $request->headers->get('Content-Type'), 'header');
        $this->same(409, (new ConflictHttpException('no'))->getStatusCode(), 'status');
        $mailer->send((new Email())->to($adminEmail)->subject('Hi'));
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        $pings = Model::recorded('pings');

        return count(Model::recorded('done')) === 1 && count(Model::recorded('mail')) === 1
            && $pings === ['ok 2025 at 00:00', 'final 2025 at 00:00', 'bad 2025 at 01:00', 'bad 2025 at 01:05', 'bad 2025 at 01:15']
            && Model::failed() === ['Ping', 'Ping'];
    }
}
