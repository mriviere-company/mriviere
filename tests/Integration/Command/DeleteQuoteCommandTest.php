<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Config\PackageSlug;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Repository\PackageRepository;
use App\Repository\QuoteRepository;
use App\Repository\QuoteSignatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * DAMA wraps each test in a rolled-back transaction: quotes created here
 * never reach the developer's database.
 */
final class DeleteQuoteCommandTest extends KernelTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->tester = new CommandTester($application->find('app:quotes:delete'));
    }

    public function testListsQuotesWhenNoIdIsGiven(): void
    {
        $quote = $this->quote('Client Liste');

        $status = $this->tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString((string) $quote->getId(), $this->tester->getDisplay());
        self::assertStringContainsString('Client Liste', $this->tester->getDisplay());
    }

    public function testDeletesAQuoteAfterConfirmation(): void
    {
        $id = $this->quote()->getId();

        $this->tester->setInputs(['yes']);
        $status = $this->tester->execute(['id' => (string) $id]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertNull($this->reload($id));
    }

    public function testKeepsTheQuoteWhenNotConfirmed(): void
    {
        $id = $this->quote()->getId();

        $this->tester->setInputs(['no']);
        $status = $this->tester->execute(['id' => (string) $id]);

        self::assertSame(Command::FAILURE, $status);
        self::assertNotNull($this->reload($id));
    }

    public function testRefusesWithoutForceWhenNotInteractive(): void
    {
        $id = $this->quote()->getId();

        $status = $this->tester->execute(['id' => (string) $id], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertNotNull($this->reload($id));
    }

    public function testAcceptsAUniqueIdPrefix(): void
    {
        $id = $this->quote()->getId();

        $status = $this->tester->execute(['id' => substr((string) $id, 0, 30), '--force' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertNull($this->reload($id));
    }

    public function testRefusesAnAmbiguousPrefix(): void
    {
        $first = $this->quote()->getId();
        $second = $this->quote()->getId();
        $common = $this->commonPrefix((string) $first, (string) $second);
        self::assertGreaterThanOrEqual(8, strlen($common), 'UUID v7 created together share their timestamp prefix');

        $status = $this->tester->execute(['id' => substr($common, 0, 8), '--force' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertNotNull($this->reload($first));
        self::assertNotNull($this->reload($second));
    }

    public function testUnknownIdFails(): void
    {
        $status = $this->tester->execute(['id' => '00000000-0000-7000-8000-000000000000', '--force' => true]);

        self::assertSame(Command::FAILURE, $status);
    }

    public function testRefusesAQuoteLinkedToStripeUnlessAllowed(): void
    {
        $quote = $this->quote();
        $quote->setStripeSubscriptionId('sub_test_123');
        $this->em()->flush();
        $id = $quote->getId();

        $refused = $this->tester->execute(['id' => (string) $id, '--force' => true]);
        self::assertSame(Command::FAILURE, $refused);
        self::assertNotNull($this->reload($id));

        $allowed = $this->tester->execute(['id' => (string) $id, '--force' => true, '--allow-stripe' => true]);
        self::assertSame(Command::SUCCESS, $allowed);
        self::assertNull($this->reload($id));
    }

    public function testRefusesASignedQuoteUnlessAllowedAndListsItsPdfs(): void
    {
        $quote = $this->quote();
        $signature = new QuoteSignature($quote, 'Jean Test', base64_encode('png'), 'jean@example.ca', '203.0.113.7', 'UA', '2026-11-28.1', 'fr', str_repeat('a', 64), new \DateTimeImmutable());
        $signature->attachPdf('test-signe.pdf', str_repeat('b', 64));
        $this->em()->persist($signature);
        $this->em()->flush();
        $id = $quote->getId();

        $refused = $this->tester->execute(['id' => (string) $id, '--force' => true]);
        self::assertSame(Command::FAILURE, $refused);
        self::assertNotNull($this->reload($id));

        $allowed = $this->tester->execute(['id' => (string) $id, '--force' => true, '--allow-signed' => true]);
        self::assertSame(Command::SUCCESS, $allowed);
        self::assertNull($this->reload($id));
        self::assertStringContainsString('test-signe.pdf', $this->tester->getDisplay());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM quote_signatures WHERE signer_name = ?', ['Jean Test']));
    }

    private function quote(string $clientName = 'Client Test'): Quote
    {
        $package = self::getContainer()->get(PackageRepository::class)->findOneBySlug(PackageSlug::Starter);
        self::assertNotNull($package);
        $quote = new Quote($package, $clientName, 'client@example.ca', '5145550000', 'Projet de test.');
        $this->em()->persist($quote);
        $this->em()->flush();

        return $quote;
    }

    private function reload(Uuid $id): ?Quote
    {
        $this->em()->clear();

        return self::getContainer()->get(QuoteRepository::class)->findById($id);
    }

    private function commonPrefix(string $a, string $b): string
    {
        $i = 0;
        while ($i < strlen($a) && $i < strlen($b) && $a[$i] === $b[$i]) {
            ++$i;
        }

        return substr($a, 0, $i);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
