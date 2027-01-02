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

        // Always the amount the client signed. A Stripe Price of the package could hold another one, without any error.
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
            // Card only (Apple Pay and Link stay available): Klarna does not cover business clients.
            // Renamed `allowed_payment_method_types` in Stripe API 2026-09-30.endive, which rejects this name.
            'payment_method_types' => ['card'],
            'metadata' => $metadata,
            'subscription_data' => ['metadata' => $metadata],
            'line_items' => [$monthly, $deposit],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ];
    }
}
