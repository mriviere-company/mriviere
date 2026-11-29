<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Config\QuoteStatus;
use App\Dto\CreatePhoneQuoteRequest;
use App\Entity\EmailRecipient;
use App\Entity\Package;
use App\Entity\Quote;
use App\Exception\RecipientUnsubscribed;
use App\Repository\EmailRecipientRepository;
use App\Service\MailerService;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\PhoneQuoteIssuer;
use App\Service\Unsubscribe\UnsubscribeLinks;
use App\Service\Unsubscribe\UnsubscribeList;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

final class PhoneQuoteIssuerTest extends TestCase
{
    /** @var list<RawMessage> */
    private array $sent = [];
    private bool $mailFails = false;
    private ?\DateTimeImmutable $optedOutAt = null;
    private EntityManagerInterface&MockObject $em;
    private LoggerInterface&MockObject $logger;
    private PhoneQuoteIssuer $issuer;
    private Package $package;

    protected function setUp(): void
    {
        $tokens = new PaymentLinkTokens(new MockClock('2026-11-29 10:00:00'), 'https://ex.test');
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('wrapInTransaction')->willReturnCallback(fn (callable $f) => $f($this->em));
        $this->logger = $this->createMock(LoggerInterface::class);
        $recipients = $this->createMock(EmailRecipientRepository::class);
        $recipients->method('findByEmail')->willReturnCallback(function (string $email): EmailRecipient {
            $recipient = new EmailRecipient($email);
            if ($this->optedOutAt !== null) {
                $recipient->unsubscribe($this->optedOutAt);
            }

            return $recipient;
        });
        $test = $this;
        $mailer = new class($test) implements MailerInterface {
            public function __construct(private PhoneQuoteIssuerTest $t)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->t->record($message);
            }
        };

        $this->issuer = new PhoneQuoteIssuer(
            $tokens,
            new MailerService($mailer, 'noreply@ex.test', 'admin@ex.test', 'https://ex.test'),
            new UnsubscribeList($this->em, $recipients, new UnsubscribeLinks('test-secret', 'https://ex.test')),
            $this->em,
            $this->logger,
        );
        $this->package = (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(209900)->setMonthlyPriceCents(4900)->setMaxPages(5);
    }

    public function record(RawMessage $message): void
    {
        if ($this->mailFails) {
            throw new \RuntimeException('smtp down');
        }
        $this->sent[] = $message;
    }

    private function request(): CreatePhoneQuoteRequest
    {
        return new CreatePhoneQuoteRequest(PackageSlug::Standard, 'Salon Exemple', 'Marie Test', 'marie@exemple.ca', '4505550100', 'fr', 'Site vitrine de cinq pages.', 209900, 4900, null);
    }

    public function testMailFailureKeepsTheQuoteAndSaysSo(): void
    {
        $this->mailFails = true;
        $this->em->expects($this->once())->method('persist')->with($this->isInstanceOf(Quote::class));
        $this->logger->expects($this->once())->method('error')->with('Phone quote email failed.');

        ['quote' => $quote, 'mailSent' => $mailSent] = $this->issuer->issue($this->request(), $this->package);

        self::assertFalse($mailSent);
        self::assertSame(QuoteStatus::Accepted, $quote->getStatus());
        self::assertSame(QuoteOrigin::Phone, $quote->getOrigin());
        self::assertNotNull($quote->getPaymentTokenHash());
    }

    public function testRefusesAnAddressThatUnsubscribed(): void
    {
        $this->optedOutAt = new \DateTimeImmutable('2026-11-20 09:00');
        $this->em->expects($this->never())->method('persist');

        try {
            $this->issuer->issue($this->request(), $this->package);
            self::fail('Expected RecipientUnsubscribed.');
        } catch (RecipientUnsubscribed $e) {
            self::assertEquals($this->optedOutAt, $e->since);
        }
        self::assertSame([], $this->sent);
    }
}
