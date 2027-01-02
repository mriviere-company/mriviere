<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class MailPreviewCommandTest extends KernelTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->tester = new CommandTester($application->find('app:mail:preview'));
    }

    public function testSendsTheReceiptToTheGivenAddressWithoutPersistingAnything(): void
    {
        $quotesBefore = $this->countQuotes();

        $status = $this->tester->execute(['type' => 'receipt', 'to' => 'preview@example.com']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(['preview@example.com'], array_map(static fn (Address $a) => $a->getAddress(), $message->getTo()));
        self::assertSame($quotesBefore, $this->countQuotes());
    }

    public function testEnglishLocaleSendsTheEnglishTemplate(): void
    {
        $status = $this->tester->execute(['type' => 'receipt', 'to' => 'preview@example.com', '--locale' => 'en']);

        self::assertSame(Command::SUCCESS, $status);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertStringContainsString('Your quote request', (string) $message->getSubject());
    }

    public function testRejectsAnUnknownType(): void
    {
        $status = $this->tester->execute(['type' => 'newsletter', 'to' => 'preview@example.com']);

        self::assertSame(Command::FAILURE, $status);
        self::assertEmailCount(0);
    }

    public function testPhonePreviewIsSentWithoutPersisting(): void
    {
        $quotesBefore = $this->countQuotes();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $recipientsBefore = (int) $connection->fetchOne('SELECT COUNT(*) FROM email_recipients');

        $status = $this->tester->execute(['type' => 'phone', 'to' => 'preview@example.com']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('Votre devis — rivierematthieu.com', $message->getSubject());
        self::assertSame($quotesBefore, $this->countQuotes());
        self::assertSame($recipientsBefore, (int) $connection->fetchOne('SELECT COUNT(*) FROM email_recipients'));
    }

    #[TestWith(['payment-failed', 'Paiement mensuel refusé'])]
    #[TestWith(['first-payment-failed', 'Premier paiement refusé'])]
    public function testFailedPaymentPreviewIsSent(string $type, string $subject): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['type' => $type, 'to' => 'preview@example.com']));

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertStringContainsString($subject, (string) $message->getSubject());
    }

    public function testCancelledSubscriptionPreviewIsSent(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['type' => 'subscription-cancelled', 'to' => 'preview@example.com']));

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertStringContainsString('Abonnement annulé', (string) $message->getSubject());
    }

    private function countQuotes(): int
    {
        return (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM quotes');
    }
}
