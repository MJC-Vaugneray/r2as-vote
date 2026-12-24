<?php

namespace App;

use App\Entity\Events;
use App\Entity\Users;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Sends the application emails. A failure is logged and reported as `false`:
 * the data is already saved, so the caller must tell the user.
 */
class VoteMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function sendAdminLink(Events $event): bool
    {
        return $this->send('event_admin', (string) $event->getMail(), 'Admin : nouveau vote créé', 'emails/new_vote.html.twig', $event);
    }

    public function sendInvitation(Users $user): bool
    {
        return $this->send('user_invite', (string) $user->getMail(), 'Votre invitation au vote', 'emails/new_user.html.twig', $user->getEventId(), $user);
    }

    private function send(string $type, string $to, string $subject, string $template, ?Events $event, ?Users $user = null): bool
    {
        $context = ['type' => $type, 'event_id' => $event?->getId(), 'user_id' => $user?->getId(), 'to' => $to];

        try {
            $this->mailer->send((new TemplatedEmail())
                ->to($to)
                ->subject($subject)
                ->htmlTemplate($template)
                ->context(['event' => $event, 'user' => $user]));
        } catch (\Throwable $e) {
            $this->logger->error('mail send failed', $context + ['error' => $e->getMessage()]);

            return false;
        }
        $this->logger->info('mail sent', $context);

        return true;
    }
}
