<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\EmailRecipient;
use App\Repository\EmailRecipientRepository;
use App\Service\MailerService;
use App\Service\Unsubscribe\UnsubscribeLinks;
use App\Util\EmailMasker;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * CASL unsubscribe link from quote emails (spec §6.4). Opening the link changes nothing:
 * mail scanners fetch links on their own; only the page's « Confirmer » POST unsubscribes.
 */
#[Route('/api/unsubscribe/{id}/{signature}', name: 'api_unsubscribe_')]
final class UnsubscribeController extends AbstractController
{
    public function __construct(
        private readonly EmailRecipientRepository $recipients,
        private readonly UnsubscribeLinks $links,
        private readonly EntityManagerInterface $em,
        private readonly MailerService $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'])]
    public function show(string $id, string $signature): JsonResponse
    {
        $recipient = $this->find($id, $signature);

        return $recipient === null ? $this->invalid() : $this->state($recipient);
    }

    #[Route('', name: 'confirm', methods: ['POST'])]
    public function confirm(string $id, string $signature): JsonResponse
    {
        $recipient = $this->find($id, $signature);
        if ($recipient === null) {
            return $this->invalid();
        }
        $now = new \DateTimeImmutable();
        if ($recipient->unsubscribe($now)) {
            $this->em->flush();
            try {
                $this->mailer->sendUnsubscribeNotification($recipient->getEmail(), $now);
            } catch (\Throwable $e) {
                $this->logger->error('Unsubscribe notification email failed.', ['recipient' => (string) $recipient->getId(), 'exception' => $e]);
            }
        }

        return $this->state($recipient);
    }

    private function find(string $id, string $signature): ?EmailRecipient
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $uuid = Uuid::fromString($id);
        if (!$this->links->verify((string) $uuid, $signature)) {
            return null;
        }

        return $this->recipients->findById($uuid);
    }

    private function state(EmailRecipient $recipient): JsonResponse
    {
        return $this->json(['maskedEmail' => EmailMasker::mask($recipient->getEmail()), 'unsubscribed' => $recipient->isUnsubscribed()]);
    }

    private function invalid(): JsonResponse
    {
        return $this->json(['error' => 'link_invalid'], 404);
    }
}
