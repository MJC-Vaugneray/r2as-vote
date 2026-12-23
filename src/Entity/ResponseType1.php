<?php

namespace App\Entity;

use App\Repository\ResponseType1Repository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ResponseType1Repository::class)]
// A voter answers a proposal only once: enforced by the database, even for concurrent requests.
#[ORM\UniqueConstraint(name: 'uniq_vote_user_proposal', fields: ['user_id', 'proposal_id'])]
class ResponseType1
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Events::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Events $event_id = null;

    #[ORM\ManyToOne(targetEntity: Users::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Users $user_id = null;

    #[ORM\ManyToOne(targetEntity: Proposal::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Proposal $proposal_id = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $positive = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $negative = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $abstention = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEventId(): ?Events
    {
        return $this->event_id;
    }

    public function setEventId(?Events $event_id): self
    {
        $this->event_id = $event_id;

        return $this;
    }

    public function getUserId(): ?Users
    {
        return $this->user_id;
    }

    public function setUserId(?Users $user_id): self
    {
        $this->user_id = $user_id;

        return $this;
    }

    public function getProposalId(): ?Proposal
    {
        return $this->proposal_id;
    }

    public function setProposalId(?Proposal $proposal_id): self
    {
        $this->proposal_id = $proposal_id;

        return $this;
    }

    public function getPositive(): ?int
    {
        return $this->positive;
    }

    public function setPositive(?int $positive): self
    {
        $this->positive = $positive;

        return $this;
    }

    public function getNegative(): ?int
    {
        return $this->negative;
    }

    public function setNegative(?int $negative): self
    {
        $this->negative = $negative;

        return $this;
    }

    public function getAbstention(): ?int
    {
        return $this->abstention;
    }

    public function setAbstention(?int $abstention): self
    {
        $this->abstention = $abstention;

        return $this;
    }
}
