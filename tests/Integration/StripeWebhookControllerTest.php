<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\PackageSlug;
use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Repository\PackageRepository;
use App\Repository\QuoteRepository;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

final class StripeWebhookControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function quote(bool $signed): Quote
    {
        $package = static::getContainer()->get(PackageRepository::class)->findOneBySlug(PackageSlug::Standard);
        $quote = new Quote($package, 'Client Test', 'jean.dupont@gmail.com', '0612345678', 'Un projet de test.');
        if ($signed) {
            $quote->accept($package, 59900, 4900, 'Bienvenue', hash('sha256', 'x'), new \DateTimeImmutable('+30 days'), new \DateTimeImmutable());
            $quote->markSigned();
        }
        $quote->setStripeCheckoutSessionId('cs_known_' . bin2hex(random_bytes(4)));
        $this->em()->persist($quote);
        $this->em()->flush();

        return $quote;
    }

    private function post(string $sessionId, ?string $clientRef, ?string $metaQuote = null, ?string $signature = null, string $paymentStatus = 'paid'): void
    {
        $object = ['id' => $sessionId, 'object' => 'checkout.session', 'customer' => 'cus_123', 'subscription' => 'sub_123', 'payment_status' => $paymentStatus];
        if ($clientRef !== null) {
            $object['client_reference_id'] = $clientRef;
        }
        if ($metaQuote !== null) {
            $object['metadata'] = ['quote_id' => $metaQuote];
        }
        $this->send('checkout.session.completed', $object, $signature);
    }

    /** @param array<string, mixed> $object */
    private function send(string $type, array $object, ?string $signature = null): void
    {
        $payload = json_encode(['id' => 'evt_test', 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $secret = (string) static::getContainer()->getParameter('app.stripe.webhook_secret');
        $time = time();
        $header = $signature ?? sprintf('t=%d,v1=%s', $time, hash_hmac('sha256', $time . '.' . $payload, $secret));
        $this->client->request('POST', '/stripe/webhook', [], [], ['HTTP_STRIPE_SIGNATURE' => $header, 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    private function reload(Quote $quote): Quote
    {
        $id = $quote->getId();
        $this->em()->clear();

        return $this->em()->find(Quote::class, $id);
    }

    public function testSignedQuoteBecomesDepositPaidWithoutAlert(): void
    {
        $quote = $this->quote(true);
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::DepositPaid, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    /** A completed session whose funds have not arrived is not a deposit. */
    public function testCompletedSessionWithoutFundsIsNotRecordedAsPaid(): void
    {
        $quote = $this->quote(true);
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId(), paymentStatus: 'unpaid');

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::Signed, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    /** First card refused, second one accepted: Stripe announces the subscription before the payment. */
    public function testSubscriptionAnnouncedBeforeThePaymentMakesTheQuoteActive(): void
    {
        $quote = $this->quote(true);
        $this->send('customer.subscription.created', $this->subscription('sub_123', ['status' => 'incomplete', 'metadata' => ['quote_id' => (string) $quote->getId()]]));
        self::assertSame(QuoteStatus::Signed, $this->reload($quote)->getStatus());

        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::Active, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    public function testSubscriptionAnnouncedAfterThePaymentMakesTheQuoteActive(): void
    {
        $quote = $this->quote(true);
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());
        $this->send('customer.subscription.created', $this->subscription('sub_123', ['status' => 'active', 'metadata' => ['quote_id' => (string) $quote->getId()]]));

        self::assertSame(QuoteStatus::Active, $this->reload($quote)->getStatus());
    }

    /** Two deliveries of the same event must not both read the pre-payment status. */
    public function testCheckoutCompletedLocksTheQuoteRow(): void
    {
        $quote = $this->quote(true);
        $this->client->enableProfiler();
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        $this->assertQuoteRowWasLocked();
    }

    private function assertQuoteRowWasLocked(): void
    {
        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $locking = array_filter(
            $collector->getQueries()['default'] ?? [],
            static fn (array $query): bool => (bool) preg_match('/\bFROM quotes\b.*\bFOR UPDATE\b/is', (string) $query['sql']),
        );
        self::assertNotEmpty($locking, 'The quote row must be read with SELECT … FOR UPDATE.');
    }

    public function testPendingQuotePaymentIsRecordedWithAlert(): void
    {
        $quote = $this->quote(false);
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        $fresh = $this->reload($quote);
        self::assertSame(QuoteStatus::DepositPaid, $fresh->getStatus());
        self::assertSame('sub_123', $fresh->getStripeSubscriptionId());
        self::assertEmailCount(1);
    }

    public function testFallbackOnClientReferenceId(): void
    {
        $quote = $this->quote(true);
        $this->post('cs_unknown_session', (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::DepositPaid, $this->reload($quote)->getStatus());
    }

    public function testFallbackOnMetadataQuoteId(): void
    {
        $quote = $this->quote(true);
        $this->post('cs_unknown_session', null, (string) $quote->getId());

        self::assertSame(QuoteStatus::DepositPaid, $this->reload($quote)->getStatus());
    }

    public function testInvalidSignatureIs400(): void
    {
        $quote = $this->quote(true);
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId(), null, 't=1,v1=bad');

        self::assertResponseStatusCodeSame(400);
        self::assertSame(QuoteStatus::Signed, $this->reload($quote)->getStatus());
    }

    public function testReplayOnDepositPaidQuoteIsIgnored(): void
    {
        $quote = $this->quote(true);
        $quote->setStatus(QuoteStatus::DepositPaid)->setStripeSubscriptionId('sub_123');
        $this->em()->flush();
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::DepositPaid, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    public function testReplayOnActiveQuoteStaysActive(): void
    {
        $quote = $this->quote(true);
        $quote->setStatus(QuoteStatus::Active)->setStripeSubscriptionId('sub_123');
        $this->em()->flush();
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::Active, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    public function testReplayMatchedBySubscriptionOnlyIsIgnored(): void
    {
        $quote = $this->quote(true);
        $quote->setStatus(QuoteStatus::DepositPaid)->setStripeSubscriptionId('sub_123');
        $this->em()->flush();
        $this->post('cs_other_session_same_subscription', (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::DepositPaid, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    public function testDifferentSessionOnDepositPaidQuoteAlertsWithoutOverwriting(): void
    {
        $quote = $this->quote(true);
        $quote->setStatus(QuoteStatus::DepositPaid)->setStripeSubscriptionId('sub_original');
        $this->em()->flush();
        $this->post('cs_other_session', (string) $quote->getId());

        self::assertResponseIsSuccessful();
        $fresh = $this->reload($quote);
        self::assertSame(QuoteStatus::DepositPaid, $fresh->getStatus());
        self::assertSame('sub_original', $fresh->getStripeSubscriptionId());
        self::assertEmailCount(1);
    }

    /**
     * Failed renewal as Stripe sends it since API version 2025-03-31: the subscription id is under `parent`.
     *
     * @return array<string, mixed>
     */
    private function failedInvoice(string $subscriptionId): array
    {
        return [
            'id' => 'in_123',
            'object' => 'invoice',
            'billing_reason' => 'subscription_cycle',
            'amount_due' => 7900,
            'attempt_count' => 1,
            'next_payment_attempt' => 1801681173,
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/acct_1/test',
            'parent' => [
                'type' => 'subscription_details',
                'quote_details' => null,
                'subscription_details' => ['subscription' => $subscriptionId, 'metadata' => []],
            ],
        ];
    }

    private function activeQuote(string $subscriptionId): Quote
    {
        $quote = $this->quote(true);
        $quote->setStatus(QuoteStatus::Active);
        $quote->setStripeSubscriptionId($subscriptionId);
        $this->em()->flush();

        return $quote;
    }

    public function testFailedMonthlyPaymentAlertsTheAdminAndKeepsTheStatus(): void
    {
        $quote = $this->activeQuote('sub_failed');
        $this->send('invoice.payment_failed', $this->failedInvoice('sub_failed'));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(static::getContainer()->getParameter('app.admin_email'), $email->getTo()[0]->getAddress());
        self::assertStringContainsString('Client Test', (string) $email->getSubject());
        self::assertSame(QuoteStatus::Active, $this->reload($quote)->getStatus());
    }

    /** Deposit + first month refused on the payment page: not a monthly payment, and the client can try again. */
    public function testRefusedFirstPaymentIsNotReportedAsAMonthlyPayment(): void
    {
        $quote = $this->quote(true);
        $quote->setStripeSubscriptionId('sub_first');
        $this->em()->flush();
        $this->send('invoice.payment_failed', ['billing_reason' => 'subscription_create', 'next_payment_attempt' => null] + $this->failedInvoice('sub_first'));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('⚠ Premier paiement refusé — Client Test', $email->getSubject());
        self::assertSame(QuoteStatus::Signed, $this->reload($quote)->getStatus());
    }

    /** Delivered late, after the client paid with another card: nothing left to report. */
    public function testRefusedFirstPaymentIsSilentOnceTheClientHasPaid(): void
    {
        $this->activeQuote('sub_first');
        $this->send('invoice.payment_failed', ['billing_reason' => 'subscription_create'] + $this->failedInvoice('sub_first'));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
    }

    public function testFailedPaymentOfAnUnknownSubscriptionIsAcceptedWithoutAlert(): void
    {
        $this->send('invoice.payment_failed', $this->failedInvoice('sub_from_elsewhere'));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function subscription(string $id, array $values = []): array
    {
        return $values + [
            'id' => $id,
            'object' => 'subscription',
            'status' => 'canceled',
            'ended_at' => 1801681173,
            'cancellation_details' => ['comment' => null, 'feedback' => null, 'reason' => 'cancellation_requested'],
            'metadata' => [],
        ];
    }

    private function monthlyRevenue(): int
    {
        return static::getContainer()->get(QuoteRepository::class)->sumMonthlyForActive();
    }

    #[TestWith([QuoteStatus::DepositPaid])]
    #[TestWith([QuoteStatus::Active])]
    public function testCancelledSubscriptionCancelsTheQuoteAndAlertsTheAdminOnly(QuoteStatus $paidStatus): void
    {
        $quote = $this->activeQuote('sub_ended');
        $quote->setStatus($paidStatus);
        $this->em()->flush();
        $revenue = $this->monthlyRevenue();

        $this->send('customer.subscription.deleted', $this->subscription('sub_ended'));

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::Cancelled, $this->reload($quote)->getStatus());
        self::assertSame($revenue - 4900, $this->monthlyRevenue());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertCount(1, $email->getTo());
        self::assertSame(static::getContainer()->getParameter('app.admin_email'), $email->getTo()[0]->getAddress());
        self::assertSame([], [...$email->getCc(), ...$email->getBcc()]);
        self::assertStringContainsString('Client Test', (string) $email->getSubject());
    }

    public function testReplayedCancellationDoesNotSendASecondAlert(): void
    {
        $quote = $this->activeQuote('sub_ended');
        $this->send('customer.subscription.deleted', $this->subscription('sub_ended'));
        $this->send('customer.subscription.deleted', $this->subscription('sub_ended'));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(1); // Both requests together.
        self::assertSame(QuoteStatus::Cancelled, $this->reload($quote)->getStatus());
    }

    /** Two deliveries of the same event must not both see a paid quote, and both send the alert. */
    public function testCancellationLocksTheQuoteRow(): void
    {
        $this->activeQuote('sub_ended');
        $this->client->enableProfiler();
        $this->send('customer.subscription.deleted', $this->subscription('sub_ended'));

        $this->assertQuoteRowWasLocked();
    }

    public function testCancellationOfAnUnknownSubscriptionIsIgnored(): void
    {
        $quote = $this->activeQuote('sub_other');
        $this->send('customer.subscription.deleted', $this->subscription('sub_from_elsewhere'));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
        self::assertSame(QuoteStatus::Active, $this->reload($quote)->getStatus());
    }

    /**
     * Stripe only sends this event for a subscription that was paid (an unpaid one expires without it): when it comes
     * first, the payment event is late. The quote is cancelled at once, and the late payment does not revive it.
     */
    #[TestWith([null])]
    #[TestWith(['sub_123'])]
    #[TestWith(['sub_earlier_attempt'])]
    public function testCancellationDeliveredBeforeThePaymentIsNotLost(?string $recordedSubscription): void
    {
        $quote = $this->quote(true);
        $quote->setStripeSubscriptionId($recordedSubscription);
        $this->em()->flush();
        $revenue = $this->monthlyRevenue();

        $this->send('customer.subscription.deleted', $this->subscription('sub_123', ['metadata' => ['quote_id' => (string) $quote->getId()]]));
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        $fresh = $this->reload($quote);
        self::assertSame(QuoteStatus::Cancelled, $fresh->getStatus());
        self::assertSame('sub_123', $fresh->getStripeSubscriptionId());
        self::assertSame($revenue, $this->monthlyRevenue());
        self::assertEmailCount(1); // The cancellation alert; the late payment adds none.
    }

    /** Re-validated or declined meanwhile: the payment event will raise its own alert, the quote is left alone. */
    public function testCancellationLeavesAQuoteThatIsNotSignedAlone(): void
    {
        $quote = $this->quote(false);
        $this->send('customer.subscription.deleted', $this->subscription('sub_123', ['metadata' => ['quote_id' => (string) $quote->getId()]]));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
        self::assertSame(QuoteStatus::Pending, $this->reload($quote)->getStatus());
    }

    /** Written without the lock, a creation event handled at the same time could bring a cancelled quote back. */
    public function testSubscriptionCreationLocksTheQuoteRow(): void
    {
        $quote = $this->quote(true);
        $this->client->enableProfiler();
        $this->send('customer.subscription.created', $this->subscription('sub_123', ['status' => 'active', 'metadata' => ['quote_id' => (string) $quote->getId()]]));

        $this->assertQuoteRowWasLocked();
    }

    public function testLateCreationEventDoesNotReviveACancelledQuote(): void
    {
        $quote = $this->activeQuote('sub_123');
        $quote->setStatus(QuoteStatus::Cancelled);
        $this->em()->flush();
        $this->send('customer.subscription.created', $this->subscription('sub_123', ['status' => 'active', 'metadata' => ['quote_id' => (string) $quote->getId()]]));

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::Cancelled, $this->reload($quote)->getStatus());
    }

    /** `stripe events resend` or a late retry of the payment event must not bring the revenue back. */
    public function testReplayedPaymentDoesNotReviveACancelledQuote(): void
    {
        $quote = $this->activeQuote('sub_123');
        $quote->setStatus(QuoteStatus::Cancelled);
        $this->em()->flush();
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(QuoteStatus::Cancelled, $this->reload($quote)->getStatus());
        self::assertEmailCount(0);
    }

    /** The client paid twice: ending the duplicate must not cancel the quote, whose first subscription still runs. */
    public function testEndingADuplicateSubscriptionKeepsTheQuoteActive(): void
    {
        $quote = $this->activeQuote('sub_first');
        $metadata = ['metadata' => ['quote_id' => (string) $quote->getId()]];
        $this->send('customer.subscription.created', $this->subscription('sub_second', ['status' => 'active'] + $metadata));
        $this->send('customer.subscription.deleted', $this->subscription('sub_second', $metadata));

        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);
        $fresh = $this->reload($quote);
        self::assertSame('sub_first', $fresh->getStripeSubscriptionId());
        self::assertSame(QuoteStatus::Active, $fresh->getStatus());
    }
}
