<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use PHPUnit\Framework\TestCase;

final class QuoteSignatureTest extends TestCase
{
    private function makeSignature(string $userAgent = 'UA'): QuoteSignature
    {
        $package = (new Package(PackageSlug::Starter, 'Starter'))
            ->setOneShotPriceCents(39900)
            ->setMonthlyPriceCents(2900)
            ->setMaxPages(3);
        $quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief.');

        return new QuoteSignature(
            $quote, 'Foo Bar', 'AAAA', 'foo@example.com', '127.0.0.1', $userAgent,
            '2026-11', 'fr', str_repeat('c', 64), new \DateTimeImmutable('2026-11-28 10:00:00'),
        );
    }

    public function testUserAgentIsTruncatedTo255(): void
    {
        $sig = $this->makeSignature(str_repeat('x', 600));
        $this->assertSame(255, strlen($sig->getUserAgent()));
    }

    public function testInvalidateMakesItNotCurrent(): void
    {
        $sig = $this->makeSignature();
        $this->assertTrue($sig->isCurrent());
        $at = new \DateTimeImmutable('2026-11-29 10:00:00');
        $sig->invalidate($at);
        $this->assertFalse($sig->isCurrent());
        $this->assertEquals($at, $sig->getInvalidatedAt());
    }

    public function testAttachPdf(): void
    {
        $sig = $this->makeSignature();
        $this->assertNull($sig->getPdfPath());
        $sig->attachPdf('quotes/a.pdf', str_repeat('d', 64));
        $this->assertSame('quotes/a.pdf', $sig->getPdfPath());
        $this->assertSame(str_repeat('d', 64), $sig->getPdfSha256());
    }
}
