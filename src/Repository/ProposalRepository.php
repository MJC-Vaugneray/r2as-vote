<?php

namespace App\Repository;

use App\Entity\Proposal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Proposal>
 */
class ProposalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Proposal::class);
    }

    /**
     * Weighted vote count for each proposal of an event.
     *
     * @return list<array{id: int, name: string, positive: int, negative: int, abstention: int, participants: int}>
     */
    public function tally(int $eventId): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT p.id, p.name,
                    COALESCE(SUM(r.positive), 0) AS positive,
                    COALESCE(SUM(r.negative), 0) AS negative,
                    COALESCE(SUM(r.abstention), 0) AS abstention,
                    COUNT(DISTINCT r.user_id_id) AS participants
             FROM proposal p
             LEFT JOIN response_type1 r ON r.proposal_id_id = p.id
             WHERE p.event_id_id = :id
             GROUP BY p.id, p.name
             ORDER BY p.id',
            ['id' => $eventId]
        );
    }
}
