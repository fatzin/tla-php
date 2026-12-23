<?php

namespace Behavior;

use App\Entity\Article;
use App\Entity\Booking;
use App\Entity\BookingStatus;
use App\Entity\Label;
use App\Entity\Price;
use App\Entity\Room;
use App\Entity\Wallet;
use App\Repository\RoomRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\ORM\TransactionRequiredException;
use Doctrine\Persistence\ManagerRegistry;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What Doctrine documents, statement by statement. */
#[Scenario]
class Doctrine
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[Process]
    public function run(EntityManagerInterface $em, RoomRepository $rooms, ManagerRegistry $registry): void
    {
        $db = $em->getConnection();

        // Persisting and the identity map
        $blue = new Room('Blue', 10);
        $em->persist($blue);
        $this->same(null, $blue->getId(), 'no id before flush');
        $this->same(0, (int) $db->fetchOne('SELECT COUNT(*) FROM room'), 'nothing is written before flush');
        $em->flush();
        $this->same(1, $blue->getId(), 'id');
        $this->same(true, $rooms->find(1) === $blue, 'the same object');
        $ana = $blue->book('Ana', 2);
        $blue->book('Bob', 3);
        $em->flush();
        $this->same(5, (int) $db->fetchOne('SELECT free_seats FROM room WHERE id = ?', [1]), 'changes are found by themselves');
        $this->same('2026-01-01', $ana->getCreatedAt()->format('Y-m-d'), 'PrePersist');
        $em->clear();
        $again = $rooms->find(1);
        $this->same(false, $again === $blue, 'another object after clear()');
        $this->same(['Ana', 'Bob'], $again->getBookings()->map(fn (Booking $booking) => $booking->getGuest())->toArray(), 'collection');

        // Proxies
        $em->clear();
        $booking = $em->find(Booking::class, 1);
        $db->executeStatement("UPDATE room SET name = 'Azure' WHERE id = 1");
        $this->same(1, $booking->getRoom()->getId(), 'the key needs no query');
        $this->same('Azure', $booking->getRoom()->getName(), 'the rest is read when it is used');
        $this->same('new', $booking->getStatus()->value, 'enum');

        // An entity already read keeps its values until it is refreshed
        $db->update('room', ['name' => 'Green'], ['id' => 1]);
        $room = $rooms->findOneBy(['name' => 'Green']);
        $this->same('Azure', $room->getName(), 'a query does not refresh');
        $em->refresh($room);
        $this->same('Green', $room->getName(), 'refresh');
        $db->update('room', ['name' => 'Red'], ['id' => 1]);
        $this->throws(TransactionRequiredException::class, fn () => $em->find(Room::class, 1, LockMode::PESSIMISTIC_WRITE), 'a lock needs a transaction');
        $em->beginTransaction();
        $em->lock($room, LockMode::PESSIMISTIC_WRITE);
        $this->same('Green', $room->getName(), 'lock() does not refresh');
        $this->same('Red', $em->find(Room::class, 1, LockMode::PESSIMISTIC_WRITE)->getName(), 'find() with a lock does');
        $em->commit();

        // Orphans and removal
        $room->cancel($room->getBookings()->first());
        $em->flush();
        $this->same(1, $em->getRepository(Booking::class)->count(['room' => $room]), 'orphanRemoval');
        $this->same(7, $room->getFreeSeats(), 'seats are back');

        // Repositories, query builder and DQL
        $em->persist($small = new Room('Small', 1));
        $em->flush();
        $this->same(['Red'], array_map(fn (Room $room) => $room->getName(), $rooms->findWithSeats(5)), 'query builder');
        $this->same(['Small', 'Red'], array_map(fn ($room) => $room->getName(), $rooms->findBy([], ['freeSeats' => 'ASC'])), 'findBy');
        $this->same('Small', $rooms->findOneByName('Small')->getName(), 'findOneByName');
        $this->same(2, $rooms->count([]), 'count');
        $rows = $em->createQuery('SELECT r.name, COUNT(b.id) AS total FROM App\Entity\Room r LEFT JOIN r.bookings b GROUP BY r.id ORDER BY total DESC, r.name')->getResult();
        $this->same([['name' => 'Red', 'total' => 1], ['name' => 'Small', 'total' => 0]], $rows, 'DQL with a join');
        $em->clear();
        $fetched = $em->createQueryBuilder()->select('r', 'b')->from(Room::class, 'r')->join('r.bookings', 'b')->where('b.guest = :guest')->setParameter('guest', 'Bob')->getQuery()->getOneOrNullResult();
        $this->same(true, $fetched->getBookings()->isInitialized(), 'fetch join');
        $this->same('Bob', $fetched->getBookings()->first()->getGuest(), 'joined entity');
        $changed = $em->createQueryBuilder()->update(Booking::class, 'b')->set('b.status', ':paid')->where('b.room = :room')->setParameter('paid', BookingStatus::Paid)->setParameter('room', $fetched)->getQuery()->execute();
        $this->same(1, $changed, 'DQL update');
        $this->same('new', $fetched->getBookings()->first()->getStatus()->value, 'an update in DQL does not touch the entities');
        $this->throws(NonUniqueResultException::class, fn () => $em->createQuery('SELECT r FROM App\Entity\Room r')->getOneOrNullResult(), 'too many');
        $this->same(2, count($db->fetchAllAssociative('SELECT * FROM room WHERE id IN (?)', [[1, 2]], [ArrayParameterType::INTEGER])), 'list parameter');
        $this->same(['Red', 'Small'], $db->createQueryBuilder()->select('name')->from('room')->orderBy('name')->fetchFirstColumn(), 'DBAL query builder');

        // UUID keys, embeddables, types, many to many
        $article = new Article('Hello', new Price(5, 'EUR'));
        $article->getLabels()->add(new Label('news'));
        $article->setMeta(['a' => 1]);
        $em->persist($article);
        $em->flush();
        $id = $article->getId();
        $em->clear();
        $article = $em->find(Article::class, $id);
        $this->same('EUR', $article->getPrice()->currency, 'embeddable');
        $this->same(['a' => 1], $article->getMeta(), 'json');
        $this->same('news', $article->getLabels()[0]->getName(), 'many to many');
        $this->same(5, (int) $db->fetchOne('SELECT price_amount FROM article'), 'columns of the embeddable');
        $article->getSeenAt()->modify('+1 year');
        $em->flush();
        $this->same('2025', substr($db->fetchOne('SELECT seen_at FROM article'), 0, 4), 'a date changed in place is not noticed');
        $this->same(null, $article->getUpdatedAt(), 'so nothing was updated');
        $article->setPrice(new Price(6, 'EUR'));
        $article->setRoom($em->getReference(Room::class, 1));
        $article->getLabels()->clear();
        $em->flush();
        $this->same('2026', $article->getUpdatedAt()->format('Y'), 'PreUpdate');
        $this->same(0, (int) $db->fetchOne('SELECT COUNT(*) FROM article_label'), 'links are removed');
        $this->same(1, (int) $db->fetchOne('SELECT room_id FROM article'), 'reference');
        $em->remove($article);
        $em->flush();
        $this->same(null, $em->find(Article::class, $id), 'removed');

        // Optimistic locks
        $em->persist($wallet = new Wallet('Ana', 100));
        $em->flush();
        $wallet->spend(10);
        $em->flush();
        $this->same(2, $wallet->getVersion(), 'version');

        // Errors
        $this->throws(ORMInvalidArgumentException::class, function () use ($em) {
            $em->persist(new Booking(new Room('New', 1), 'x', 1));
            $em->flush();
        }, 'no cascade');
        $em->clear();
        $em->persist(new Room('Small', 1));
        $this->throws(UniqueConstraintViolationException::class, fn () => $em->flush(), 'unique');
        $this->same(false, $em->isOpen(), 'closed');
        $this->throws(EntityManagerClosed::class, fn () => $em->flush(), 'closed manager');
        $this->same(true, $registry->resetManager()->isOpen(), 'reset');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
