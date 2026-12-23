<?php

namespace App\Repository;

use App\Entity\Room;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Room> */
class RoomRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Room::class);
    }

    /** @return Room[] */
    public function findWithSeats(int $seats): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.freeSeats >= :seats')
            ->setParameter('seats', $seats)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
