<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Config\QuoteStatus;
use App\Entity\Package;
use App\Entity\Quote;
use App\Exception\InvalidQuoteTransition;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class QuoteTest extends TestCase
{
    public function testQuoteCopiesPackagePrices(): void
    {
        $package = new Package(PackageSlug::Standard, 'STANDARD');
        $package->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);

        $quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief de projet.');

        $this->assertInstanceOf(Uuid::class, $quote->getId());
        $this->assertSame(59900, $quote->getTotalOneShotCents());
        $this->assertSame(4900, $quote->getTotalMonthlyCents());
        $this->assertSame(QuoteStatus::Pending, $quote->getStatus());
    }

    public function testStatusTransitionUpdatesTimestamp(): void
    {
        $package = (new Package(PackageSlug::Starter, 'STARTER'))
            ->setOneShotPriceCents(39900)
            ->setMonthlyPriceCents(2900)
            ->setMaxPages(3);

        $quote = new Quote($package, 'Bar', 'bar@example.com', '0600000000', 'Brief.');
        $initial = $quote->getUpdatedAt();
        usleep(2000);
        $quote->setStatus(QuoteStatus::DepositPaid);

        $this->assertSame(QuoteStatus::DepositPaid, $quote->getStatus());
        $this->assertGreaterThan($initial, $quote->getUpdatedAt());
    }

    public function testStripeIdsAreNullableAndSettable(): void
    {
        $package = (new Package(PackageSlug::Premium, 'PREMIUM'))
            ->setOneShotPriceCents(89900)
            ->setMonthlyPriceCents(7900)
            ->setMaxPages(8);
        $quote = new Quote($package, 'Baz', 'baz@example.com', '0612345678', 'Brief.');

        $this->assertNull($quote->getStripeCheckoutSessionId());
        $quote->setStripeCheckoutSessionId('cs_test_123');
        $this->assertSame('cs_test_123', $quote->getStripeCheckoutSessionId());
    }

    private function makeQuote(int $oneShot = 59900): Quote
    {
        $package = (new Package(PackageSlug::Starter, 'STARTER'))
            ->setOneShotPriceCents($oneShot)
            ->setMonthlyPriceCents(2900)
            ->setMaxPages(3);

        return new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief.');
    }

    private function standardPackage(): Package
    {
        return (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(59900)
            ->setMonthlyPriceCents(4900)
            ->setMaxPages(5);
    }

    private function acceptQuote(Quote $quote, \DateTimeImmutable $now): void
    {
        $quote->accept($this->standardPackage(), 69900, 5900, 'Plus de pages', str_repeat('a', 64), $now->modify('+30 days'), $now);
    }

    public function testAcceptFromPendingStoresEverything(): void
    {
        $quote = $this->makeQuote();
        $now = new \DateTimeImmutable('2026-11-28 10:00:00');
        $this->acceptQuote($quote, $now);

        $this->assertSame(QuoteStatus::Accepted, $quote->getStatus());
        $this->assertSame(PackageSlug::Standard, $quote->getPackage()->getSlug());
        $this->assertSame(69900, $quote->getTotalOneShotCents());
        $this->assertSame(5900, $quote->getTotalMonthlyCents());
        $this->assertSame('Plus de pages', $quote->getAdminMessage());
        $this->assertSame(str_repeat('a', 64), $quote->getPaymentTokenHash());
        $this->assertEquals($now->modify('+30 days'), $quote->getPaymentTokenExpiresAt());
        $this->assertEquals($now, $quote->getAcceptedAt());
    }

    public function testAcceptIsAllowedAgainFromAcceptedAndSigned(): void
    {
        $now = new \DateTimeImmutable('2026-11-28 10:00:00');
        $quote = $this->makeQuote();
        $this->acceptQuote($quote, $now);
        $this->acceptQuote($quote, $now->modify('+1 day'));
        $this->assertSame(QuoteStatus::Accepted, $quote->getStatus());

        $quote->markSigned();
        $this->acceptQuote($quote, $now->modify('+2 days'));
        $this->assertSame(QuoteStatus::Accepted, $quote->getStatus());
    }

    public function testAcceptFromDepositPaidThrows(): void
    {
        $quote = $this->makeQuote();
        $quote->setStatus(QuoteStatus::DepositPaid);
        $this->expectException(InvalidQuoteTransition::class);
        $this->acceptQuote($quote, new \DateTimeImmutable());
    }

    public function testDeclineKeepsTheLinkSoTheClientSeesTheRefusal(): void
    {
        $now = new \DateTimeImmutable('2026-11-28 10:00:00');
        $quote = $this->makeQuote();
        $this->acceptQuote($quote, $now);
        $hash = $quote->getPaymentTokenHash();
        $expiresAt = $quote->getPaymentTokenExpiresAt();
        $quote->decline('Désolé', $now);

        $this->assertSame(QuoteStatus::Declined, $quote->getStatus());
        $this->assertNotNull($hash);
        $this->assertSame($hash, $quote->getPaymentTokenHash());
        $this->assertEquals($expiresAt, $quote->getPaymentTokenExpiresAt());
        $this->assertSame('Désolé', $quote->getAdminMessage());
    }

    public function testDeclineFromActiveThrows(): void
    {
        $quote = $this->makeQuote();
        $quote->setStatus(QuoteStatus::Active);
        $this->expectException(InvalidQuoteTransition::class);
        $quote->decline(null, new \DateTimeImmutable());
    }

    public function testMarkSignedOnlyFromAccepted(): void
    {
        $quote = $this->makeQuote();
        try {
            $quote->markSigned();
            $this->fail('Expected InvalidQuoteTransition');
        } catch (InvalidQuoteTransition) {
        }

        $this->acceptQuote($quote, new \DateTimeImmutable());
        $quote->markSigned();
        $this->assertSame(QuoteStatus::Signed, $quote->getStatus());
    }

    public function testPaymentLinkExpiry(): void
    {
        $now = new \DateTimeImmutable('2026-11-28 10:00:00');
        $quote = $this->makeQuote();
        $this->assertTrue($quote->isPaymentLinkExpired($now));

        $quote->accept($this->standardPackage(), 59900, 4900, null, str_repeat('b', 64), $now, $now);
        $this->assertTrue($quote->isPaymentLinkExpired($now));

        $quote->accept($this->standardPackage(), 59900, 4900, null, str_repeat('b', 64), $now->modify('+1 second'), $now);
        $this->assertFalse($quote->isPaymentLinkExpired($now));
    }

    public function testDepositRoundsHalfCents(): void
    {
        $quote = $this->makeQuote(59999);
        $this->assertSame(30000, $quote->getDepositCents());
    }

    public function testClearCheckoutSession(): void
    {
        $quote = $this->makeQuote();
        $quote->setStripeCheckoutSessionId('cs_1');
        $quote->clearCheckoutSession();
        $this->assertNull($quote->getStripeCheckoutSessionId());
    }

    public function testOriginDefaultsToWebAndCanBePhone(): void
    {
        $package = new Package(PackageSlug::Starter, 'STARTER');
        $package->setOneShotPriceCents(119900)->setMonthlyPriceCents(2900)->setMaxPages(3);
        $quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief de projet.');

        $this->assertSame(QuoteOrigin::Web, $quote->getOrigin());
        $quote->setOrigin(QuoteOrigin::Phone);
        $this->assertSame(QuoteOrigin::Phone, $quote->getOrigin());
    }
}
