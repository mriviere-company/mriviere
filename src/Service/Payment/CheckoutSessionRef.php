<?php

declare(strict_types=1);

namespace App\Service\Payment;

final readonly class CheckoutSessionRef
{
    public function __construct(
        public string $id,
        public string $url,
    ) {
    }
}
