<?php

declare(strict_types=1);

namespace App\Service\Payment;

use Stripe\StripeObject;

/** What the site needs from the Stripe invoice of a failed subscription payment. */
final readonly class FailedInvoice
{
    public function __construct(
        public string $subscriptionId,
        public int $amountDueCents,
        public int $attemptCount,
        /** Null once Stripe has stopped retrying. */
        public ?\DateTimeImmutable $nextAttemptAt,
        public ?string $invoiceUrl,
        /** Deposit + first month, refused on the payment page: the client can try again there. */
        public bool $firstPayment = false,
    ) {
    }

    /** Null when the invoice does not belong to a subscription (one-off invoice). */
    public static function fromStripe(StripeObject $invoice): ?self
    {
        // Moved under `parent` by Stripe API 2025-03-31; the root field only exists in older versions.
        $subscription = $invoice->parent->subscription_details->subscription ?? $invoice->subscription ?? null;
        if (!is_string($subscription)) {
            return null;
        }
        $nextAttempt = $invoice->next_payment_attempt ?? null;
        $url = $invoice->hosted_invoice_url ?? null;

        return new self(
            $subscription,
            (int) ($invoice->amount_due ?? 0),
            (int) ($invoice->attempt_count ?? 0),
            is_int($nextAttempt) ? new \DateTimeImmutable('@' . $nextAttempt) : null,
            is_string($url) ? $url : null,
            ($invoice->billing_reason ?? null) === 'subscription_create',
        );
    }
}
