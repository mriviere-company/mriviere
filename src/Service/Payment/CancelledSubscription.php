<?php

declare(strict_types=1);

namespace App\Service\Payment;

use Stripe\StripeObject;

/** What the site needs from a Stripe subscription that has ended. */
final readonly class CancelledSubscription
{
    public function __construct(
        public string $subscriptionId,
        public ?\DateTimeImmutable $endedAt,
        /** Stripe's `cancellation_details.reason`: cancellation_requested, payment_failed or payment_disputed. */
        public ?string $reason,
    ) {
    }

    public static function fromStripe(StripeObject $subscription): self
    {
        $endedAt = $subscription->ended_at ?? null;
        $reason = $subscription->cancellation_details->reason ?? null;

        return new self(
            (string) $subscription->id,
            is_int($endedAt) ? new \DateTimeImmutable('@' . $endedAt) : null,
            is_string($reason) ? $reason : null,
        );
    }
}
