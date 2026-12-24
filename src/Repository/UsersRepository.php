<?php

namespace App\Repository;

use App\Entity\Events;
use App\Entity\ResponseType1;
use App\Entity\Users;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Users>
 */
class UsersRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Users::class);
    }

    /**
     * Voters who answered at least one proposal, in alphabetical order
     * (voting order would help guess who voted what).
     *
     * @return list<Users>
     */
    public function findParticipants(Events $event): array
    {
        return $this->createQueryBuilder('u')
            ->where('u.event_id = :event')
            ->andWhere('EXISTS (SELECT r.id FROM ' . ResponseType1::class . ' r WHERE r.user_id = u)')
            ->setParameter('event', $event)
            ->orderBy('u.name')->addOrderBy('u.id')
            ->getQuery()
            ->getResult();
    }
}
