<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\PackageSlug;
use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Repository\PackageRepository;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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

    private function post(string $sessionId, ?string $clientRef, ?string $metaQuote = null, ?string $signature = null): void
    {
        $object = ['id' => $sessionId, 'object' => 'checkout.session', 'customer' => 'cus_123', 'subscription' => 'sub_123'];
        if ($clientRef !== null) {
            $object['client_reference_id'] = $clientRef;
        }
        if ($metaQuote !== null) {
            $object['metadata'] = ['quote_id' => $metaQuote];
        }
        $payload = json_encode(['id' => 'evt_test', 'object' => 'event', 'type' => 'checkout.session.completed', 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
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

    /** Two deliveries of the same event must not both read the pre-payment status. */
    public function testCheckoutCompletedLocksTheQuoteRow(): void
    {
        $quote = $this->quote(true);
        $this->client->enableProfiler();
        $this->post((string) $quote->getStripeCheckoutSessionId(), (string) $quote->getId());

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
}
