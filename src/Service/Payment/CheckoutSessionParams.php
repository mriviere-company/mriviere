<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Quote;

final readonly class CheckoutSessionParams
{
    /**
     * @return array<string, mixed>
     */
    public function build(Quote $quote, string $successUrl, string $cancelUrl): array
    {
        $package = $quote->getPackage();
        $quoteId = (string) $quote->getId();
        $slug = $package->getSlug()->value;
        $english = $quote->getLocale() === 'en';
        $name = $package->getName();
        $metadata = ['quote_id' => $quoteId, 'package' => $slug];

        $priceId = $package->getStripeMonthlyPriceId();
        if ($quote->getTotalMonthlyCents() === $package->getMonthlyPriceCents() && $priceId !== null && $priceId !== '') {
            $monthly = ['price' => $priceId, 'quantity' => 1];
        } else {
            $monthly = [
                'price_data' => [
                    'currency' => 'cad',
                    'unit_amount' => $quote->getTotalMonthlyCents(),
                    'recurring' => ['interval' => 'month'],
                    'product_data' => [
                        'name' => $english ? sprintf('Monthly plan %s', $name) : sprintf('Abonnement mensuel %s', $name),
                    ],
                ],
                'quantity' => 1,
            ];
        }

        $deposit = [
            'price_data' => [
                'currency' => 'cad',
                'unit_amount' => $quote->getDepositCents(),
                'product_data' => [
                    'name' => $english ? sprintf('50%% deposit — %s build', $name) : sprintf('Acompte 50 %% — création %s', $name),
                ],
            ],
            'quantity' => 1,
        ];

        return [
            'mode' => 'subscription',
            'customer_email' => $quote->getClientEmail(),
            'client_reference_id' => $quoteId,
            'payment_method_collection' => 'always',
            'metadata' => $metadata,
            'subscription_data' => ['metadata' => $metadata],
            'line_items' => [$monthly, $deposit],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ];
    }
}
