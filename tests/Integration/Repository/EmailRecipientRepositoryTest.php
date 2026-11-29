<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\EmailRecipient;
use App\Repository\EmailRecipientRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EmailRecipientRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private EmailRecipientRepository $repo;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repo = self::getContainer()->get(EmailRecipientRepository::class);
    }

    private function recipient(): EmailRecipient
    {
        $recipient = new EmailRecipient('marie@exemple.ca');
        $this->em->persist($recipient);
        $this->em->flush();

        return $recipient;
    }

    public function testMarkUnsubscribedRecordsTheFirstConfirmation(): void
    {
        $recipient = $this->recipient();

        self::assertTrue($this->repo->markUnsubscribed($recipient, new \DateTimeImmutable('2026-12-01 10:00')));

        $this->em->clear();
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00'), $this->repo->findByEmail('marie@exemple.ca')?->getUnsubscribedAt());
    }

    public function testMarkUnsubscribedIgnoresAConfirmationAnotherRequestAlreadyRecorded(): void
    {
        $recipient = $this->recipient();
        // The other « Confirmer » click committed first: this copy of the row is now stale.
        $this->em->createQuery('UPDATE App\Entity\EmailRecipient r SET r.unsubscribedAt = :at WHERE r.id = :id')
            ->setParameter('at', new \DateTimeImmutable('2026-12-01 10:00'), 'datetime_immutable')
            ->setParameter('id', $recipient->getId(), 'uuid')
            ->execute();
        self::assertNull($recipient->getUnsubscribedAt());

        self::assertFalse($this->repo->markUnsubscribed($recipient, new \DateTimeImmutable('2026-12-01 10:00:01')));
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00'), $recipient->getUnsubscribedAt());
    }
}
