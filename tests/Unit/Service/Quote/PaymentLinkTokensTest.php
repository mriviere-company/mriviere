<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Service\Quote\PaymentLinkTokens;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PaymentLinkTokensTest extends TestCase
{
    private function tokens(): PaymentLinkTokens
    {
        return new PaymentLinkTokens(new MockClock('2026-11-28 10:00:00'), 'https://ex.test');
    }

    private function quote(): Quote
    {
        $package = (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);

        $quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief de projet.');
        $quote->setLocale('en');

        return $quote;
    }

    public function testIssueProducesUrlSafeTokenAndHash(): void
    {
        $issued = $this->tokens()->issue();

        $this->assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/', $issued->raw));
        $this->assertSame(hash('sha256', $issued->raw), $issued->hash);
    }

    public function testIssueExpiresInThirtyDays(): void
    {
        $issued = $this->tokens()->issue();

        $this->assertEquals(new \DateTimeImmutable('2026-12-28 10:00:00'), $issued->expiresAt);
    }

    public function testMatches(): void
    {
        $tokens = $this->tokens();
        $issued = $tokens->issue();
        $quote = $this->quote();

        $this->assertFalse($tokens->matches($quote, $issued->raw));

        $quote->accept($quote->getPackage(), 59900, 4900, null, $issued->hash, $issued->expiresAt, $tokens->now());

        $this->assertTrue($tokens->matches($quote, $issued->raw));
        $this->assertFalse($tokens->matches($quote, 'other'));
        $this->assertFalse($tokens->matches($quote, ''));
    }

    public function testUrl(): void
    {
        $quote = $this->quote();

        $this->assertSame(
            'https://ex.test/devis/paiement/'.$quote->getId()->toRfc4122().'?t=abc&locale=en',
            $this->tokens()->url($quote, 'abc'),
        );
    }
}
