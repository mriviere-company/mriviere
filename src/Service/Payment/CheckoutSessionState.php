<?php

declare(strict_types=1);

namespace App\Service\Payment;

/** What the payment provider reports about a stored Checkout session. */
final readonly class CheckoutSessionState
{
    private function __construct(
        public CheckoutSessionStatus $status,
        /** Set only for an open session. */
        public ?string $url = null,
    ) {
    }

    public static function open(string $url): self
    {
        return new self(CheckoutSessionStatus::Open, $url);
    }

    public static function complete(): self
    {
        return new self(CheckoutSessionStatus::Complete);
    }

    public static function gone(): self
    {
        return new self(CheckoutSessionStatus::Gone);
    }
}
