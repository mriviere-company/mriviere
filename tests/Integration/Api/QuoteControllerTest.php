<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Config\PackageSlug;
use App\Entity\Quote;
use App\Repository\PackageRepository;
use App\Repository\QuoteSignatureRepository;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\QuoteReviewService;
use App\Tests\Double\FakeCheckoutGateway;
use App\Tests\Double\SignaturePng;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class QuoteControllerTest extends WebTestCase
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

    /** @return array{0: Quote, 1: string} quote + raw token */
    private function acceptedQuote(int $oneShot = 59900, int $monthly = 4900, ?Quote $existing = null): array
    {
        $c = static::getContainer();
        $package = $c->get(PackageRepository::class)->findOneBySlug(PackageSlug::Standard);
        $quote = $existing ?? new Quote($package, 'Client Test', 'jean.dupont@gmail.com', '0612345678', 'Un projet de test.');
        $tokens = $c->get(PaymentLinkTokens::class);
        $issued = $tokens->issue();
        $quote->accept($package, $oneShot, $monthly, 'Bienvenue', $issued->hash, $issued->expiresAt, $tokens->now());
        if ($existing === null) {
            $this->em()->persist($quote);
        }
        $this->em()->flush();

        return [$quote, $issued->raw];
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function call(string $method, string $uri, ?array $body = null): array
    {
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], $body === null ? null : json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function signBody(string $token, ?string $signature = null): array
    {
        return ['t' => $token, 'signerName' => 'Jean Dupont', 'accepted' => true, 'signature' => $signature ?? SignaturePng::dataUrl()];
    }

    private function gateway(): FakeCheckoutGateway
    {
        return static::getContainer()->get(FakeCheckoutGateway::class);
    }

    public function testCreateQuoteNoLongerCallsStripe(): void
    {
        $body = $this->call('POST', '/api/quotes', [
            'package' => 'standard', 'clientName' => 'Jean Dupont', 'clientEmail' => 'jean@example.com',
            'clientPhone' => '0612345678', 'projectDescription' => 'Un site pour mon commerce local.', 'locale' => 'fr',
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('pending', $body['status']);
        self::assertArrayNotHasKey('checkoutUrl', $body);
        self::assertSame([], $this->gateway()->created);
    }

    public function testShowReturnsNoPersonalData(): void
    {
        [$quote] = $this->acceptedQuote();
        $body = $this->call('GET', '/api/quotes/' . $quote->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['id', 'maskedEmail', 'status'], $this->sorted($body));
        self::assertSame('j•••@gmail.com', $body['maskedEmail']);
    }

    /** @param array<string, mixed> $a @return list<string> */
    private function sorted(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    public function testPaymentWithValidToken(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $body = $this->call('GET', sprintf('/api/quotes/%s/payment?t=%s', $quote->getId(), $raw));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('accepted', $body['status']);
        self::assertFalse($body['expired']);
        self::assertSame(59900, $body['totalOneShot']);
        self::assertSame(4900, $body['totalMonthly']);
        self::assertSame($body['deposit'] + $body['totalMonthly'], $body['dueNow']);
        self::assertSame('STANDARD', $body['package']['name']);
        self::assertSame('standard', $body['package']['slug']);
        self::assertNull($body['signature']);
        self::assertNotEmpty($body['cgvVersion']);
        self::assertSame('Bienvenue', $body['adminMessage']);
    }

    public function testPaymentWithOddAmountRoundsLikeStripe(): void
    {
        [$quote, $raw] = $this->acceptedQuote(59999);
        $body = $this->call('GET', sprintf('/api/quotes/%s/payment?t=%s', $quote->getId(), $raw));

        self::assertSame(30000, $body['deposit']);
        self::assertSame(34900, $body['dueNow']);
    }

    public function testPaymentWithWrongTokenIs404(): void
    {
        [$quote] = $this->acceptedQuote();
        $body = $this->call('GET', sprintf('/api/quotes/%s/payment?t=nope', $quote->getId()));

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'link_invalid'], $body);

        $unknown = $this->call('GET', '/api/quotes/018f0000-0000-7000-8000-000000000000/payment?t=nope');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'link_invalid'], $unknown);
    }

    public function testOldTokenAfterRevalidationIs404(): void
    {
        [$quote, $raw1] = $this->acceptedQuote();
        [, $raw2] = $this->acceptedQuote(59900, 4900, $quote);

        $body = $this->call('GET', sprintf('/api/quotes/%s/payment?t=%s', $quote->getId(), $raw1));
        self::assertResponseStatusCodeSame(404);
        self::assertSame('link_invalid', $body['error']);

        $this->call('GET', sprintf('/api/quotes/%s/payment?t=%s', $quote->getId(), $raw2));
        self::assertResponseStatusCodeSame(200);
    }

    public function testSignThenCheckout(): void
    {
        [$quote, $raw] = $this->acceptedQuote();

        $body = $this->call('POST', sprintf('/api/quotes/%s/sign', $quote->getId()), $this->signBody($raw));
        self::assertResponseStatusCodeSame(200);
        self::assertSame('signed', $body['status']);
        self::assertSame('Jean Dupont', $body['signature']['signerName']);

        $checkout = $this->call('POST', sprintf('/api/quotes/%s/checkout', $quote->getId()), ['t' => $raw]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('https://checkout.test/1', $checkout['checkoutUrl']);
    }

    public function testCheckoutWhilePreviousSessionIsCompletingIs409(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $quote->markSigned();
        $quote->setStripeCheckoutSessionId('cs_test_paid_waiting_webhook');
        $this->em()->flush();
        // The client paid this session; checkout.session.completed has not been processed yet.
        $this->gateway()->markComplete('cs_test_paid_waiting_webhook');

        $body = $this->call('POST', sprintf('/api/quotes/%s/checkout', $quote->getId()), ['t' => $raw]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'payment_processing'], $body);
        self::assertSame([], $this->gateway()->created);
    }

    public function testDoubleSignIs409(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $uri = sprintf('/api/quotes/%s/sign', $quote->getId());
        $this->call('POST', $uri, $this->signBody($raw));
        $body = $this->call('POST', $uri, $this->signBody($raw));

        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_signable', $body['error']);
        self::assertSame('signed', $body['status']);
    }

    public function testEmptySignatureIs400(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $body = $this->call('POST', sprintf('/api/quotes/%s/sign', $quote->getId()), $this->signBody($raw, ''));

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['error' => 'invalid_signature'], $body);
    }

    public function testCheckoutBeforeSignatureIs409(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $body = $this->call('POST', sprintf('/api/quotes/%s/checkout', $quote->getId()), ['t' => $raw]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_payable', $body['error']);
        self::assertSame('accepted', $body['status']);
        self::assertSame([], $this->gateway()->created);
    }

    public function testDeclinedQuoteLinkShowsTheRefusalAndCannotBeSignedOrPaid(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        static::getContainer()->get(QuoteReviewService::class)->decline($quote, 'Hors périmètre');

        $body = $this->call('GET', sprintf('/api/quotes/%s/payment?t=%s', $quote->getId(), $raw));
        self::assertResponseStatusCodeSame(200);
        self::assertSame('declined', $body['status']);
        self::assertSame('Hors périmètre', $body['adminMessage']);

        $body = $this->call('POST', sprintf('/api/quotes/%s/sign', $quote->getId()), $this->signBody($raw));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_signable', $body['error']);
        self::assertSame('declined', $body['status']);

        $body = $this->call('POST', sprintf('/api/quotes/%s/checkout', $quote->getId()), ['t' => $raw]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_payable', $body['error']);
        self::assertSame('declined', $body['status']);
        self::assertSame([], $this->gateway()->created);
    }

    public function testExpiredLinkIs410(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $this->em()->getConnection()->executeStatement(
            'UPDATE quotes SET payment_token_expires_at = :d WHERE id = :id',
            ['d' => '2020-01-01 00:00:00', 'id' => $quote->getId()->toBinary()],
        );
        $this->em()->clear();

        $body = $this->call('POST', sprintf('/api/quotes/%s/sign', $quote->getId()), $this->signBody($raw));
        self::assertResponseStatusCodeSame(410);
        self::assertSame(['error' => 'link_expired'], $body);
    }

    public function testSignedPdfDownload(): void
    {
        [$quote, $raw] = $this->acceptedQuote();
        $this->call('POST', sprintf('/api/quotes/%s/sign', $quote->getId()), $this->signBody($raw));

        $this->client->request('GET', sprintf('/api/quotes/%s/signed-pdf?t=%s', $quote->getId(), $raw));
        self::assertResponseStatusCodeSame(200);
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', $this->client->getInternalResponse()->getContent());

        $this->call('GET', sprintf('/api/quotes/%s/signed-pdf?t=wrong', $quote->getId()));
        self::assertResponseStatusCodeSame(404);
    }

    public function testSignatureRecordsTheClientIpBehindCloudflare(): void
    {
        [$quote, $raw] = $this->acceptedQuote();

        $this->signFrom($quote, $raw, '173.245.48.10', '203.0.113.7');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('203.0.113.7', $this->signatureIp($quote));
    }

    public function testForwardedForFromANonCloudflareAddressIsIgnored(): void
    {
        [$quote, $raw] = $this->acceptedQuote();

        $this->signFrom($quote, $raw, '198.51.100.9', '203.0.113.7');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('198.51.100.9', $this->signatureIp($quote));
    }

    private function signFrom(Quote $quote, string $raw, string $remoteAddr, string $forwardedFor): void
    {
        $this->client->request('POST', sprintf('/api/quotes/%s/sign', $quote->getId()), [], [], [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $remoteAddr,
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
        ], json_encode($this->signBody($raw)));
    }

    private function signatureIp(Quote $quote): ?string
    {
        return static::getContainer()->get(QuoteSignatureRepository::class)->findCurrentFor($quote)?->getIp();
    }
}
