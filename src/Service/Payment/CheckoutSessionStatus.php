<?php

declare(strict_types=1);

namespace App\Service\Payment;

enum CheckoutSessionStatus: string
{
    /** Still payable: the client can be sent back to its URL. */
    case Open = 'open';
    /** The client finished paying; the webhook may not have landed yet. */
    case Complete = 'complete';
    /** Expired, or unknown to the current Stripe account (e.g. a test-mode id with live keys). */
    case Gone = 'gone';
}
