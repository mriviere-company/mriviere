<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Config\QuoteStatus;
use App\Entity\EmailRecipient;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Exception\RecipientUnsubscribed;
use App\Repository\EmailRecipientRepository;
use App\Repository\QuoteSignatureRepository;
use App\Service\MailerService;
use App\Service\Payment\CheckoutSessionParams;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\QuoteCheckoutService;
use App\Service\Quote\QuoteReviewService;
use App\Service\Unsubscribe\UnsubscribeLinks;
use App\Service\Unsubscribe\UnsubscribeList;
use App\Tests\Double\FakeCheckoutGateway;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

final class QuoteReviewServiceTest extends TestCase
{
    private FakeCheckoutGateway $gateway;
    /** @var list<RawMessage> */
    private array $sent = [];
    private bool $mailFails = false;
    private ?\DateTimeImmutable $optedOutAt = null;
    private QuoteReviewService $service;
    private ?QuoteSignature $currentSignature = null;
    private LoggerInterface $logger;
    private Package $package;
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $em;

    protected function setUp(): void
    {
        $this->gateway = new FakeCheckoutGateway();
        $clock = new MockClock('2026-11-28 10:00:00');
        $tokens = new PaymentLinkTokens($clock, 'https://ex.test');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $f) => $f($em));
        $this->em = $em;
        $checkout = new QuoteCheckoutService($this->gateway, new CheckoutSessionParams(), $tokens, $em, 'https://ex.test');

        $self = $this;
        $mailer = new class($self) implements MailerInterface {
            public function __construct(private QuoteReviewServiceTest $t)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->t->record($message);
            }
        };
        $signatures = $this->createMock(QuoteSignatureRepository::class);
        $signatures->method('findCurrentFor')->willReturnCallback(fn () => $this->currentSignature);
        $this->logger = $this->createMock(LoggerInterface::class);
        $recipients = $this->createMock(EmailRecipientRepository::class);
        $recipients->method('findByEmail')->willReturnCallback(function (string $email): EmailRecipient {
            $recipient = new EmailRecipient($email);
            if ($this->optedOutAt !== null) {
                $recipient->unsubscribe($this->optedOutAt);
            }

            return $recipient;
        });

        $this->service = new QuoteReviewService(
            $checkout,
            $tokens,
            new MailerService($mailer, 'noreply@ex.test', 'admin@ex.test', 'https://ex.test'),
            $signatures,
            $em,
            $this->logger,
            new UnsubscribeList($em, $recipients, new UnsubscribeLinks('test-secret', 'https://ex.test')),
        );
        $this->package = (new Package(PackageSlug::Standard, 'Standard'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);
    }

    public function record(RawMessage $message): void
    {
        if ($this->mailFails) {
            throw new \RuntimeException('smtp down');
        }
        $this->sent[] = $message;
    }

    private function quote(): Quote
    {
        return new Quote($this->package, 'Foo', 'foo@example.com', '0612345678', 'Brief de projet.');
    }

    public function testAcceptIssuesTokenAndSendsLink(): void
    {
        $quote = $this->quote();

        $mailSent = $this->service->accept($quote, $this->package, 59900, 4900, 'Bienvenue');

        $this->assertTrue($mailSent);
        $this->assertSame(QuoteStatus::Accepted, $quote->getStatus());
        $this->assertCount(1, $this->sent);
        $this->assertInstanceOf(TemplatedEmail::class, $this->sent[0]);
        $url = $this->sent[0]->getContext()['paymentUrl'];
        $this->assertSame(1, preg_match('/[?&]t=([A-Za-z0-9_-]+)/', $url, $m));
        $this->assertSame(hash('sha256', $m[1]), $quote->getPaymentTokenHash());
    }

    public function testReacceptInvalidatesCurrentSignature(): void
    {
        $quote = $this->quote();
        $quote->accept($this->package, 59900, 4900, null, 'h', new \DateTimeImmutable('2026-12-28'), new \DateTimeImmutable('2026-11-27'));
        $quote->markSigned();
        $this->currentSignature = new QuoteSignature($quote, 'Foo', 'data', 'foo@example.com', '1.1.1.1', 'ua', 'v1', 'fr', 'hash', new \DateTimeImmutable('2026-11-27'));

        $this->service->accept($quote, $this->package, 69900, 5500, null);

        $this->assertNotNull($this->currentSignature->getInvalidatedAt());
        $this->assertSame(QuoteStatus::Accepted, $quote->getStatus());
    }

    public function testAcceptCancelsOpenSession(): void
    {
        $quote = $this->quote();
        $quote->setStripeCheckoutSessionId('cs_old');
        $this->gateway->open['cs_old'] = 'https://checkout.test/old';

        $this->service->accept($quote, $this->package, 59900, 4900, null);

        $this->assertContains('cs_old', $this->gateway->expired);
        $this->assertNull($quote->getStripeCheckoutSessionId());
    }

    public function testMailFailureDoesNotThrowAndIsReported(): void
    {
        $this->mailFails = true;
        $this->logger->expects($this->once())->method('error');
        $quote = $this->quote();

        // The raw token only exists in that email: the admin must know it was not sent.
        $mailSent = $this->service->accept($quote, $this->package, 59900, 4900, null);

        $this->assertFalse($mailSent);
        $this->assertSame(QuoteStatus::Accepted, $quote->getStatus());
    }

    public function testDeclineCancelsSessionAndSendsMail(): void
    {
        $quote = $this->quote();
        $quote->setStripeCheckoutSessionId('cs_old');
        $this->gateway->open['cs_old'] = 'https://checkout.test/old';

        $this->service->decline($quote, 'Désolé');

        $this->assertSame(QuoteStatus::Declined, $quote->getStatus());
        $this->assertContains('cs_old', $this->gateway->expired);
        $this->assertCount(1, $this->sent);
    }

    public function testAcceptAndDeclineLockTheRow(): void
    {
        $quote = $this->quote();
        $this->em->expects($this->exactly(2))->method('refresh')->with($quote, LockMode::PESSIMISTIC_WRITE);

        $this->service->accept($quote, $this->package, 59900, 4900, null);
        $this->service->decline($quote, null);
    }

    public function testNoEmailWhenTheTransitionThrows(): void
    {
        $quote = $this->quote();
        $quote->setStatus(QuoteStatus::DepositPaid);

        try {
            $this->service->accept($quote, $this->package, 59900, 4900, null);
            $this->fail('Expected a transition exception.');
        } catch (\DomainException|\LogicException|\RuntimeException) {
        }
        $this->assertSame([], $this->sent);
    }

    public function testAcceptRefusesAnAddressThatUnsubscribed(): void
    {
        $this->optedOutAt = new \DateTimeImmutable('2026-11-20 09:00');
        $quote = $this->quote()->setOrigin(QuoteOrigin::Phone);

        try {
            $this->service->accept($quote, $this->package, 59900, 4900, null);
            $this->fail('Expected RecipientUnsubscribed.');
        } catch (RecipientUnsubscribed $e) {
            $this->assertEquals($this->optedOutAt, $e->since);
        }
        $this->assertSame(QuoteStatus::Pending, $quote->getStatus());
        $this->assertSame([], $this->sent);
    }
}
