<?php

namespace App\Controller;

use App\Entity\Events;
use App\Entity\Proposal;
use App\Entity\Users;
use App\Repository\ProposalRepository;
use App\Repository\ResponseType1Repository;
use App\Repository\UsersRepository;
use App\VoteMailer;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Reader;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Creates and administers a vote. There are no accounts: whoever knows the
 * event UUID is its organizer.
 */
class CreateVoteController extends AbstractController
{
    private const MAX_IMPORT = 5000;

    #[Route('/new-vote', name: 'create_vote', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        VoteMailer $mailer,
        EntityManagerInterface $entityManager,
        RateLimiterFactoryInterface $createVoteLimiter,
        LoggerInterface $logger
    ): Response {
        $event = (new Events())->setUuid(uuid_create(UUID_TYPE_RANDOM));
        $form = $this->createFormBuilder($event)
            ->add('name', TextType::class, ['empty_data' => ''])
            ->add('description', TextareaType::class, ['required' => false])
            ->add('mail', EmailType::class, ['empty_data' => ''])
            ->add('save', SubmitType::class)
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$createVoteLimiter->create($request->getClientIp())->consume()->isAccepted()) {
                $form->addError(new FormError('Trop de votes créés récemment depuis cette adresse. Réessayez dans une heure.'));

                return $this->render('create_vote/index.html.twig', ['form' => $form], new Response(status: 429));
            }

            $entityManager->persist($event);
            $entityManager->flush();

            // Do not log the UUID: it grants admin rights.
            $logger->info('event created', [
                'event_id' => $event->getId(),
                'event_name' => $event->getName(),
                'admin_mail' => $event->getMail(),
            ]);

            if ($mailer->sendAdminLink($event)) {
                $this->addFlash('success', 'Vote créé. Votre lien d\'administration vous a été envoyé par email.');
            } else {
                $this->addFlash('warning', 'Votre vote a été créé, mais l\'email de confirmation n\'a pas pu être envoyé. Conservez l\'adresse de cette page : c\'est votre lien d\'administration.');
            }

            return $this->redirectToRoute('param_vote', ['uuid' => $event->getUuid()]);
        }

        return $this->render('create_vote/index.html.twig', ['form' => $form]);
    }

    #[Route('/param-vote/{uuid:event}', name: 'param_vote', methods: ['GET'])]
    public function paramvote(Events $event, UsersRepository $users): Response
    {
        return $this->render('create_vote/param_vote.html.twig', [
            'event' => $event,
            'participants' => count($users->findParticipants($event)),
        ]);
    }

    #[Route('/param-proposals/{uuid:event}', name: 'param_proposals', methods: ['GET', 'POST'])]
    public function paramproposals(Request $request, Events $event, EntityManagerInterface $entityManager): Response
    {
        $proposal = (new Proposal())->setEventId($event);
        $form = $this->createFormBuilder($proposal)
            ->add('name', TextType::class, ['empty_data' => ''])
            ->add('save', SubmitType::class)
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($proposal);
            $entityManager->flush();

            $this->addFlash('success', 'La proposition a été ajoutée.');

            return $this->redirectToRoute('param_proposals', ['uuid' => $event->getUuid()]);
        }

        return $this->render('create_vote/param_proposals.html.twig', ['event' => $event, 'form' => $form]);
    }

    #[Route('/disable/{uuid:event}', name: 'disablevote', methods: ['POST'])]
    public function disablevote(Request $request, Events $event, EntityManagerInterface $entityManager): Response
    {
        $this->checkCsrf($request, 'disable_vote' . $event->getUuid());
        $event->setState(false);
        $entityManager->flush();
        $this->addFlash('success', 'Le vote est clos.');

        return $this->redirectToRoute('param_vote', ['uuid' => $event->getUuid()]);
    }

    #[Route('/enable/{uuid:event}', name: 'enablevote', methods: ['POST'])]
    public function enablevote(Request $request, Events $event, EntityManagerInterface $entityManager): Response
    {
        $this->checkCsrf($request, 'enable_vote' . $event->getUuid());
        $event->setState(true);
        $entityManager->flush();
        $this->addFlash('success', 'Le vote est ouvert.');

        return $this->redirectToRoute('param_vote', ['uuid' => $event->getUuid()]);
    }

    #[Route('/results/{uuid:event}', name: 'results', methods: ['GET'])]
    public function results(Events $event, ProposalRepository $proposals, UsersRepository $users): Response
    {
        return $this->render('create_vote/results.html.twig', [
            'event' => $event,
            'proposals' => $proposals->tally($event->getId()),
            'participants' => $users->findParticipants($event),
        ]);
    }

    #[Route('/delete-user/{uuid:event}/{userid}', name: 'deleteuser', requirements: ['userid' => '\d+'], methods: ['POST'])]
    public function deleteuser(
        Request $request,
        Events $event,
        #[MapEntity(id: 'userid')] Users $user,
        ResponseType1Repository $responses,
        EntityManagerInterface $entityManager
    ): Response {
        $this->checkCsrf($request, 'delete_user' . $user->getId());
        $this->checkSameEvent($event, $user->getEventId());

        foreach ($responses->findBy(['user_id' => $user]) as $vote) {
            $entityManager->remove($vote);
        }
        $entityManager->remove($user);
        $entityManager->flush();
        $this->addFlash('success', 'Le votant et ses votes associés ont été supprimés.');

        return $this->redirectToRoute('list_users', ['uuid' => $event->getUuid()]);
    }

    #[Route('/resend-invitation/{uuid:event}/{userid}', name: 'resend_invitation', requirements: ['userid' => '\d+'], methods: ['POST'])]
    public function resendInvitation(
        Request $request,
        Events $event,
        #[MapEntity(id: 'userid')] Users $user,
        VoteMailer $mailer,
        RateLimiterFactoryInterface $inviteLimiter
    ): Response {
        $this->checkCsrf($request, 'resend_invitation' . $user->getId());
        $this->checkSameEvent($event, $user->getEventId());

        if (!$inviteLimiter->create($request->getClientIp())->consume()->isAccepted()) {
            $this->addFlash('error', 'Trop d\'invitations envoyées aujourd\'hui. Réessayez demain.');
        } elseif ($mailer->sendInvitation($user)) {
            $this->addFlash('success', sprintf('Invitation renvoyée à %s.', $user->getMail()));
        } else {
            $this->addFlash('error', sprintf('L\'email à %s n\'a pas pu être envoyé. Réessayez plus tard.', $user->getMail()));
        }

        return $this->redirectToRoute('list_users', ['uuid' => $event->getUuid()]);
    }

    #[Route('/delete-proposal/{uuid:event}/{proposalid}', name: 'deleteproposal', requirements: ['proposalid' => '\d+'], methods: ['POST'])]
    public function deleteproposal(
        Request $request,
        Events $event,
        #[MapEntity(id: 'proposalid')] Proposal $proposal,
        ResponseType1Repository $responses,
        EntityManagerInterface $entityManager
    ): Response {
        $this->checkCsrf($request, 'delete_proposal' . $proposal->getId());
        $this->checkSameEvent($event, $proposal->getEventId());

        foreach ($responses->findBy(['proposal_id' => $proposal]) as $vote) {
            $entityManager->remove($vote);
        }
        $entityManager->remove($proposal);
        $entityManager->flush();
        $this->addFlash('success', 'La proposition et ses votes associés ont été supprimés.');

        return $this->redirectToRoute('param_proposals', ['uuid' => $event->getUuid()]);
    }

    #[Route('/list-users/{uuid:event}', name: 'list_users', methods: ['GET'])]
    public function listusers(Events $event, UsersRepository $users): Response
    {
        return $this->render('create_vote/list_users.html.twig', [
            'event' => $event,
            'users' => $users->findBy(['event_id' => $event], ['name' => 'ASC', 'id' => 'ASC']),
            'participantIds' => array_map(static fn (Users $u) => $u->getId(), $users->findParticipants($event)),
        ]);
    }

    #[Route('/param-users/{uuid:event}', name: 'param_users', methods: ['GET', 'POST'])]
    public function paramusers(
        Request $request,
        Events $event,
        VoteMailer $mailer,
        EntityManagerInterface $entityManager,
        RateLimiterFactoryInterface $inviteLimiter
    ): Response {
        $user = (new Users())->setUuid(uuid_create(UUID_TYPE_RANDOM))->setEventId($event);
        $form = $this->createFormBuilder($user)
            ->add('mail', EmailType::class, ['empty_data' => ''])
            ->add('name', TextType::class, ['empty_data' => ''])
            ->add('factor', ChoiceType::class, ['choices' => array_combine(range(1, 10), range(1, 10))])
            ->add('save', SubmitType::class)
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (isset($this->knownVoters($event)[$this->identity($user)])) {
                $form->get('mail')->addError(new FormError('Cette personne est déjà inscrite à ce vote.'));
            } elseif (!$inviteLimiter->create($request->getClientIp())->consume()->isAccepted()) {
                $form->addError(new FormError('Trop d\'invitations envoyées aujourd\'hui. Réessayez demain.'));
            } else {
                $entityManager->persist($user);
                $entityManager->flush();

                if ($mailer->sendInvitation($user)) {
                    $this->addFlash('success', 'Le votant a été ajouté et un email lui a été envoyé.');
                } else {
                    $this->addFlash('warning', 'Le votant a été ajouté, mais l\'email n\'a pas pu être envoyé. Vous pouvez le renvoyer depuis la liste des votants.');
                }

                return $this->redirectToRoute('param_users', ['uuid' => $event->getUuid()]);
            }
        }

        return $this->render('create_vote/param_users.html.twig', ['event' => $event, 'form' => $form]);
    }

    #[Route('/param-users-batch/{uuid:event}', name: 'param_users_batch', methods: ['GET', 'POST'])]
    public function paramusersbatch(
        Request $request,
        Events $event,
        VoteMailer $mailer,
        EntityManagerInterface $entityManager,
        ValidatorInterface $validator,
        RateLimiterFactoryInterface $inviteLimiter,
        LoggerInterface $logger
    ): Response {
        $form = $this->createFormBuilder()
            ->add('csv', TextareaType::class, ['constraints' => [new NotBlank()]])
            ->add('save', SubmitType::class)
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            [$users, $errors, $skipped] = $this->parseVoters($form->get('csv')->getData(), $event, $validator);

            if (!$errors && $users && !$inviteLimiter->create($request->getClientIp())->consume(count($users))->isAccepted()) {
                $errors[] = 'Trop d\'invitations envoyées aujourd\'hui. Réessayez demain.';
            }

            if (!$errors) {
                foreach ($users as $user) {
                    $entityManager->persist($user);
                }
                $entityManager->flush();

                $failed = [];
                foreach ($users as $user) {
                    if (!$mailer->sendInvitation($user)) {
                        $failed[] = $user->getMail();
                    }
                }
                $logger->info('batch invite completed', ['event_id' => $event->getId(), 'total' => count($users), 'failures' => count($failed)]);

                if ($users) {
                    $this->addFlash('success', count($users) > 1 ? sprintf('%d votants importés.', count($users)) : '1 votant importé.');
                }
                if ($skipped) {
                    $this->addFlash('warning', $skipped > 1 ? sprintf('%d lignes ignorées : ces personnes sont déjà inscrites.', $skipped) : '1 ligne ignorée : cette personne est déjà inscrite.');
                }
                if ($failed) {
                    $this->addFlash('warning', sprintf(
                        'Emails non envoyés : %d (%s). Renvoyez-les depuis la liste des votants.',
                        count($failed),
                        implode(', ', array_slice($failed, 0, 10)) . (count($failed) > 10 ? '…' : '')
                    ));
                }

                return $this->redirectToRoute('list_users', ['uuid' => $event->getUuid()]);
            }

            foreach (array_slice($errors, 0, 10) as $error) {
                $form->get('csv')->addError(new FormError($error));
            }
            $form->get('csv')->addError(new FormError(count($errors) > 10
                ? sprintf('… et %d autres erreurs. Aucun votant n\'a été importé.', count($errors) - 10)
                : 'Aucun votant n\'a été importé.'));
        }

        return $this->render('create_vote/param_users_batch.html.twig', ['event' => $event, 'form' => $form]);
    }

    /**
     * Parses "name,mail,factor" rows (comma, semicolon or tab separated, optional header).
     *
     * @return array{list<Users>, list<string>, int} voters to create, errors, number of rows already registered
     */
    private function parseVoters(string $csv, Events $event, ValidatorInterface $validator): array
    {
        $users = $errors = [];
        $skipped = 0;
        $known = $this->knownVoters($event);

        $firstLine = strtok($csv, "\r\n") ?: '';
        $delimiter = ',';
        foreach ([';', "\t"] as $candidate) {
            if (substr_count($firstLine, $candidate) > substr_count($firstLine, $delimiter)) {
                $delimiter = $candidate;
            }
        }
        $records = Reader::fromString($csv)->setDelimiter($delimiter)->getRecords(['name', 'mail', 'factor']);

        $first = true;
        foreach ($records as $offset => $record) {
            [$name, $mail, $factor] = array_map(static fn (?string $v) => trim((string) $v), array_values($record));
            $isHeader = $first && in_array(mb_strtolower($mail), ['mail', 'email', 'e-mail'], true);
            $first = false;
            if ($isHeader || $name . $mail . $factor === '') {
                continue;
            }

            $user = (new Users())
                ->setUuid(uuid_create(UUID_TYPE_RANDOM))
                ->setEventId($event)
                ->setName($name)
                ->setMail($mail)
                ->setFactor($factor === '' ? 1 : (ctype_digit($factor) ? (int) $factor : 0));

            foreach ($validator->validate($user) as $violation) {
                $label = ['name' => 'nom', 'mail' => 'email', 'factor' => 'nombre de voix'][$violation->getPropertyPath()] ?? '';
                $errors[] = sprintf('Ligne %d, %s : %s', $offset + 1, $label, $violation->getMessage());
            }

            if (isset($known[$this->identity($user)])) {
                ++$skipped;
                continue;
            }
            $known[$this->identity($user)] = true;
            $users[] = $user;
        }

        if (count($users) > self::MAX_IMPORT) {
            $errors = [sprintf('Le CSV dépasse la limite de %d votants.', self::MAX_IMPORT)];
        }

        return [$users, $errors, $skipped];
    }

    /** @return array<string, true> */
    private function knownVoters(Events $event): array
    {
        $known = [];
        foreach ($event->getUsers() as $user) {
            $known[$this->identity($user)] = true;
        }

        return $known;
    }

    /** Name + email: two people may share one address (contact@…). */
    private function identity(Users $user): string
    {
        return mb_strtolower($user->getMail() . "\n" . $user->getName());
    }

    private function checkCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->get('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function checkSameEvent(Events $event, ?Events $owner): void
    {
        if ($event !== $owner) {
            throw $this->createNotFoundException('Item does not belong to this event.');
        }
    }
}
