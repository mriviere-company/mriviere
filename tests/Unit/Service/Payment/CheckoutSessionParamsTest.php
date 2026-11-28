<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Payment;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Service\Payment\CheckoutSessionParams;
use PHPUnit\Framework\TestCase;

final class CheckoutSessionParamsTest extends TestCase
{
    private function quote(int $oneShot = 59900, int $monthly = 4900, ?string $priceId = 'price_std', string $locale = 'fr'): Quote
    {
        $package = (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5)
            ->setStripeMonthlyPriceId($priceId);
        $quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief.');
        $quote->setTotalOneShotCents($oneShot)->setTotalMonthlyCents($monthly)->setLocale($locale);

        return $quote;
    }

    /** @return array<string, mixed> */
    private function build(Quote $q): array
    {
        return (new CheckoutSessionParams())->build($q, 'https://x/ok', 'https://x/ko');
    }

    public function testStandardMonthlyUsesPackagePriceId(): void
    {
        $this->assertSame(['price' => 'price_std', 'quantity' => 1], $this->build($this->quote())['line_items'][0]);
    }

    public function testCustomMonthlyUsesPriceData(): void
    {
        $line = $this->build($this->quote(monthly: 5500))['line_items'][0];
        $this->assertSame(5500, $line['price_data']['unit_amount']);
        $this->assertSame('cad', $line['price_data']['currency']);
        $this->assertSame('month', $line['price_data']['recurring']['interval']);
        $this->assertSame('Abonnement mensuel STANDARD', $line['price_data']['product_data']['name']);
    }

    public function testMissingPriceIdFallsBackToPriceData(): void
    {
        foreach ([null, ''] as $id) {
            $line = $this->build($this->quote(priceId: $id))['line_items'][0];
            $this->assertArrayNotHasKey('price', $line);
            $this->assertSame(4900, $line['price_data']['unit_amount']);
        }
    }

    public function testDepositIsOneTimeLineInCad(): void
    {
        $line = $this->build($this->quote())['line_items'][1];
        $this->assertSame(29950, $line['price_data']['unit_amount']);
        $this->assertSame('cad', $line['price_data']['currency']);
        $this->assertArrayNotHasKey('recurring', $line['price_data']);
        $this->assertSame('Acompte 50 % — création STANDARD', $line['price_data']['product_data']['name']);
    }

    public function testOddDepositRounding(): void
    {
        $this->assertSame(30000, $this->build($this->quote(oneShot: 59999))['line_items'][1]['price_data']['unit_amount']);
    }

    public function testMetadataAndUrls(): void
    {
        $q = $this->quote();
        $p = $this->build($q);
        $this->assertSame('subscription', $p['mode']);
        $this->assertSame('foo@example.com', $p['customer_email']);
        $this->assertSame((string) $q->getId(), $p['client_reference_id']);
        $this->assertSame(['quote_id' => (string) $q->getId(), 'package' => 'standard'], $p['metadata']);
        $this->assertSame($p['metadata'], $p['subscription_data']['metadata']);
        $this->assertSame('https://x/ok', $p['success_url']);
        $this->assertSame('https://x/ko', $p['cancel_url']);
    }

    public function testEnglishLabels(): void
    {
        $lines = $this->build($this->quote(monthly: 5500, locale: 'en'))['line_items'];
        $this->assertSame('Monthly plan STANDARD', $lines[0]['price_data']['product_data']['name']);
        $this->assertSame('50% deposit — STANDARD build', $lines[1]['price_data']['product_data']['name']);
    }
}
