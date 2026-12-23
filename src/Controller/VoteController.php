<?php

namespace App\Controller;

use App\Entity\Proposal;
use App\Entity\ResponseType1;
use App\Entity\Users;
use App\Repository\ResponseType1Repository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

class VoteController extends AbstractController
{
    #[Route('/vote/{uuid:user}', name: 'vote', methods: ['GET'])]
    public function index(Users $user, ResponseType1Repository $responses): Response
    {
        $event = $user->getEventId();

        if (!$event->getState()) {
            return $this->render('vote/deactivated_vote.html.twig', ['user' => $user, 'event' => $event]);
        }

        return $this->render('vote/index.html.twig', [
            'user' => $user,
            'event' => $event,
            'votedIds' => array_map(
                static fn (ResponseType1 $r) => $r->getProposalId()->getId(),
                $responses->findBy(['user_id' => $user])
            ),
        ]);
    }

    #[Route('/vote/{uuid:user}/1/{proposalid}/{status}', name: 'submitvotetype1', requirements: ['proposalid' => '\d+', 'status' => 'positive|negative|abstention'], methods: ['POST'])]
    public function submitvotetype1(
        Request $request,
        Users $user,
        #[MapEntity(id: 'proposalid')] Proposal $proposal,
        string $status,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger
    ): Response {
        $tokenId = 'vote_type1' . $user->getUuid() . '-' . $proposal->getId() . '-' . $status;
        if (!$this->isCsrfTokenValid($tokenId, $request->request->get('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $event = $user->getEventId();
        if ($proposal->getEventId() !== $event) {
            throw $this->createNotFoundException('Proposal not found');
        }

        $redirect = $this->redirectToRoute('vote', ['uuid' => $user->getUuid(), '_fragment' => 'proposition-' . $proposal->getId()]);

        // The page may have stayed open past closing; the redirect shows the closed page.
        if (!$event->getState()) {
            return $redirect;
        }

        $vote = (new ResponseType1())->setEventId($event)->setUserId($user)->setProposalId($proposal);
        match ($status) {
            'positive' => $vote->setPositive($user->getFactor()),
            'negative' => $vote->setNegative($user->getFactor()),
            default => $vote->setAbstention($user->getFactor()),
        };

        try {
            $entityManager->persist($vote);
            $entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('error', 'Vous avez déjà voté pour cette proposition.');

            return $redirect;
        }

        $logger->info('vote received', [
            'event_id' => $event->getId(),
            'user_id' => $user->getId(),
            'proposal_id' => $proposal->getId(),
        ]);
        $this->addFlash('success', 'Votre vote est enregistré.');

        return $redirect;
    }
}
