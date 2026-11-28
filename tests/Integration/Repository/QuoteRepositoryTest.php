<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Repository\PackageRepository;
use App\Repository\QuoteRepository;
use App\Repository\QuoteSignatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Regression: quote ids are UUID v7 stored by Symfony's `uuid` type as 16 raw bytes. They must
 * survive a round-trip to the database, otherwise a quote cannot be reloaded by its id (admin
 * detail, confirmation page, payment link, Stripe webhook). DAMA rolls every write back.
 */
final class QuoteRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function package(): Package
    {
        $package = self::getContainer()->get(PackageRepository::class)->findOneBySlug(PackageSlug::Starter);
        self::assertNotNull($package, 'The STARTER package must exist (fixtures).');

        return $package;
    }

    public function testQuotesCanBeReloadedByIdAfterClear(): void
    {
        $package = $this->package();
        $expected = [];
        for ($i = 1; $i <= 5; ++$i) {
            $quote = new Quote($package, sprintf('Client %d', $i), sprintf('client%d@example.com', $i), '0612345678', 'Projet.');
            $this->em->persist($quote);
            $expected[] = [$quote->getId(), $quote->getClientName()];
        }
        $this->em->flush();
        $this->em->clear();

        $repo = self::getContainer()->get(QuoteRepository::class);
        foreach ($expected as [$id, $clientName]) {
            $reloaded = $repo->findById($id);
            self::assertNotNull($reloaded, sprintf('Quote %s (%s) could not be reloaded by id.', $id, bin2hex($id->toBinary())));
            self::assertSame($clientName, $reloaded->getClientName());
            self::assertTrue($id->equals($reloaded->getId()));
        }
    }

    public function testSignatureLinksBackToItsQuoteAfterClear(): void
    {
        $quote = new Quote($this->package(), 'Client Signataire', 'signer@example.com', '0612345678', 'Projet.');
        $signature = new QuoteSignature(
            $quote, 'Client Signataire', 'AAAA', 'signer@example.com', '127.0.0.1', 'PHPUnit',
            '2026-11', 'fr', str_repeat('c', 64), new \DateTimeImmutable('2026-11-28 10:00:00'),
        );
        $this->em->persist($quote);
        $this->em->persist($signature);
        $this->em->flush();
        $id = $quote->getId();
        $this->em->clear();

        $reloaded = self::getContainer()->get(QuoteRepository::class)->findById($id);
        self::assertNotNull($reloaded, sprintf('Quote %s could not be reloaded by id.', $id));

        $signatures = self::getContainer()->get(QuoteSignatureRepository::class)->findAllFor($reloaded);
        self::assertCount(1, $signatures);
        self::assertSame('Client Signataire', $signatures[0]->getSignerName());
    }
}
