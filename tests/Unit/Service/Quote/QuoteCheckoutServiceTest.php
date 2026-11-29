<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Exception\InvalidPaymentLink;
use App\Exception\InvalidQuoteTransition;
use App\Exception\PaymentAlreadyInProgress;
use App\Exception\PaymentLinkExpired;
use App\Service\Payment\CheckoutSessionParams;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\QuoteCheckoutService;
use App\Tests\Double\FakeCheckoutGateway;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class QuoteCheckoutServiceTest extends TestCase
{
    private const RAW = 'raw-token-value';

    private FakeCheckoutGateway $gateway;
    private QuoteCheckoutService $service;
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $em;

    protected function setUp(): void
    {
        $this->gateway = new FakeCheckoutGateway();
        $tokens = new PaymentLinkTokens(new MockClock('2026-11-28 10:00:00'), 'https://ex.test');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $f) => $f($em));
        $this->em = $em;
        $this->service = new QuoteCheckoutService($this->gateway, new CheckoutSessionParams(), $tokens, $em, 'https://ex.test');
    }

    private function quote(bool $sign = true, string $expires = '2026-12-28 10:00:00'): Quote
    {
        $package = (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);
        $quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief de projet.');
        $quote->setLocale('en');
        $quote->accept($package, 59900, 4900, null, hash('sha256', self::RAW), new \DateTimeImmutable($expires), new \DateTimeImmutable('2026-11-28 10:00:00'));
        if ($sign) {
            $quote->markSigned();
        }

        return $quote;
    }

    public function testCreatesSessionForSignedQuote(): void
    {
        $quote = $this->quote();

        $url = $this->service->checkoutUrl($quote, self::RAW);

        $this->assertCount(1, $this->gateway->created);
        $this->assertSame('cs_test_fake_1', $quote->getStripeCheckoutSessionId());
        $this->assertSame('https://checkout.test/1', $url);
        $this->assertStringContainsString('/devis/confirmation/', $this->gateway->created[0]['success_url']);
        $this->assertStringContainsString('locale=en', $this->gateway->created[0]['success_url']);
    }

    public function testReusesOpenSession(): void
    {
        $quote = $this->quote();

        $first = $this->service->checkoutUrl($quote, self::RAW);
        $second = $this->service->checkoutUrl($quote, self::RAW);

        $this->assertCount(1, $this->gateway->created);
        $this->assertSame($first, $second);
    }

    public function testRecreatesWhenStoredSessionNoLongerOpen(): void
    {
        $quote = $this->quote();
        $this->service->checkoutUrl($quote, self::RAW);
        $this->gateway->open = [];

        $url = $this->service->checkoutUrl($quote, self::RAW);

        $this->assertCount(2, $this->gateway->created);
        $this->assertSame('https://checkout.test/2', $url);
        $this->assertSame('cs_test_fake_2', $quote->getStripeCheckoutSessionId());
    }

    public function testRefusesWrongToken(): void
    {
        $this->expectException(InvalidPaymentLink::class);
        try {
            $this->service->checkoutUrl($this->quote(), 'wrong');
        } finally {
            $this->assertCount(0, $this->gateway->created);
        }
    }

    public function testRefusesUnsignedQuote(): void
    {
        $this->expectException(InvalidQuoteTransition::class);
        $this->service->checkoutUrl($this->quote(false), self::RAW);
    }

    public function testRefusesExpiredLink(): void
    {
        $this->expectException(PaymentLinkExpired::class);
        $this->service->checkoutUrl($this->quote(true, '2026-11-27 10:00:00'), self::RAW);
    }

    public function testCompletedSessionRefusesASecondCheckout(): void
    {
        $quote = $this->quote();
        $this->service->checkoutUrl($quote, self::RAW);
        // The client paid on Stripe; the webhook has not landed yet.
        $this->gateway->markComplete('cs_test_fake_1');

        try {
            $this->service->checkoutUrl($quote, self::RAW);
            $this->fail('A completed session must not lead to a second checkout.');
        } catch (PaymentAlreadyInProgress) {
        }

        $this->assertCount(1, $this->gateway->created);
        $this->assertSame('cs_test_fake_1', $quote->getStripeCheckoutSessionId());
        $this->assertSame([], $this->gateway->expired);
    }

    public function testCancelOpenSessionExpiresAndClears(): void
    {
        $quote = $this->quote();
        $quote->setStripeCheckoutSessionId('cs_x');
        $this->gateway->open['cs_x'] = 'https://checkout.test/x';

        $this->service->cancelOpenSession($quote);

        $this->assertSame(['cs_x'], $this->gateway->expired);
        $this->assertNull($quote->getStripeCheckoutSessionId());
    }

    public function testCancelOpenSessionLeavesACompletedSessionAlone(): void
    {
        $quote = $this->quote();
        $quote->setStripeCheckoutSessionId('cs_paid');
        $this->gateway->markComplete('cs_paid');

        $this->service->cancelOpenSession($quote);

        $this->assertSame([], $this->gateway->expired);
        // Kept so the late webhook still matches it and a new checkout stays refused.
        $this->assertSame('cs_paid', $quote->getStripeCheckoutSessionId());
    }

    public function testCancelOpenSessionForgetsAGoneSessionWithoutCallingStripe(): void
    {
        $quote = $this->quote();
        $quote->setStripeCheckoutSessionId('cs_test_from_test_mode');

        $this->service->cancelOpenSession($quote);

        $this->assertSame([], $this->gateway->expired);
        $this->assertNull($quote->getStripeCheckoutSessionId());
    }

    public function testCancelUrlIsThePaymentPage(): void
    {
        $this->service->checkoutUrl($this->quote(), self::RAW);

        $cancel = $this->gateway->created[0]['cancel_url'];
        $this->assertStringContainsString('/devis/paiement/', $cancel);
        $this->assertStringContainsString('t=' . self::RAW, $cancel);
    }

    public function testLocksTheQuoteRowBeforeChecking(): void
    {
        $quote = $this->quote();
        $this->em->expects($this->once())->method('refresh')->with($quote, LockMode::PESSIMISTIC_WRITE);

        $this->service->checkoutUrl($quote, self::RAW);
    }
}
