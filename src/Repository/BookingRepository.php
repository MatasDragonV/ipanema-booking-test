<?php

namespace App\Repository;

use App\Entity\Booking;
use App\Entity\Calendar;
use App\Entity\User;
use App\Enum\BookingStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Booking> */
class BookingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Booking::class);
    }

    public function hasActive(Calendar $calendar, User $client, \DateTimeImmutable $startsAt): bool
    {
        return null !== $this->findOneBy(['calendar' => $calendar, 'client' => $client, 'startsAt' => $startsAt, 'status' => BookingStatus::Active]);
    }

    /** @return list<Booking> */
    public function ofClient(User $client, bool $upcoming): array
    {
        $qb = $this->createQueryBuilder('b')->addSelect('c', 'o')->join('b.calendar', 'c')->join('c.owner', 'o')
            ->where('b.client = :client')->setParameter('client', $client);
        // Предстоящие: активные и не закончившиеся. Все остальное, включая отмененные, это история.
        $since = new \DateTimeImmutable('-'.Booking::MINUTES.' minutes');
        $qb->andWhere($upcoming ? 'b.status = :active AND b.startsAt > :since' : 'b.status <> :active OR b.startsAt <= :since')
            ->setParameter('active', BookingStatus::Active)->setParameter('since', $since, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('b.startsAt', $upcoming ? 'ASC' : 'DESC')->setMaxResults(200);

        return $qb->getQuery()->getResult();
    }

    /** @return list<Booking> */
    public function ofCalendar(Calendar $calendar, bool $upcoming, int $limit = 500): array
    {
        $since = new \DateTimeImmutable('-'.Booking::MINUTES.' minutes');

        return $this->createQueryBuilder('b')->addSelect('u')->join('b.client', 'u')
            ->where('b.calendar = :calendar')->setParameter('calendar', $calendar)
            ->andWhere($upcoming ? 'b.status = :active AND b.startsAt > :since' : 'b.status <> :active OR b.startsAt <= :since')
            ->setParameter('active', BookingStatus::Active)->setParameter('since', $since, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('b.startsAt', $upcoming ? 'ASC' : 'DESC')->addOrderBy('b.createdAt', 'ASC')
            ->setMaxResults($limit)->getQuery()->getResult();
    }
}
