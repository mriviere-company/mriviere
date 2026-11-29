<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EmailRecipient;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/** @extends ServiceEntityRepository<EmailRecipient> */
class EmailRecipientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EmailRecipient::class);
    }

    public function findByEmail(string $email): ?EmailRecipient
    {
        return $this->findOneBy(['email' => EmailRecipient::normalize($email)]);
    }

    public function findById(Uuid $id): ?EmailRecipient
    {
        return $this->find($id);
    }

    /**
     * Records the opt-out; true only for the request that recorded it. The row lock serialises
     * two simultaneous « Confirmer » clicks, so the owner gets a single notification.
     */
    public function markUnsubscribed(EmailRecipient $recipient, \DateTimeImmutable $now): bool
    {
        $em = $this->getEntityManager();

        return $em->wrapInTransaction(static function () use ($em, $recipient, $now): bool {
            $em->refresh($recipient, LockMode::PESSIMISTIC_WRITE);
            $recorded = $recipient->unsubscribe($now);
            $em->flush();

            return $recorded;
        });
    }

    /**
     * @param list<string> $emails
     * @return array<string, \DateTimeImmutable> unsubscription date keyed by normalized address
     */
    public function unsubscribedAmong(array $emails): array
    {
        $normalized = array_values(array_unique(array_map(EmailRecipient::normalize(...), $emails)));
        if ($normalized === []) {
            return [];
        }
        /** @var list<EmailRecipient> $rows */
        $rows = $this->createQueryBuilder('r')
            ->where('r.email IN (:emails)')
            ->andWhere('r.unsubscribedAt IS NOT NULL')
            ->setParameter('emails', $normalized)
            ->getQuery()
            ->getResult();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->getEmail()] = $row->getUnsubscribedAt();
        }

        return $out;
    }
}
