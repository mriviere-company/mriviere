<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Payment;

use App\Service\Payment\CancelledSubscription;
use PHPUnit\Framework\TestCase;
use Stripe\Subscription;

final class CancelledSubscriptionTest extends TestCase
{
    public function testReadsTheEndDateAndTheReason(): void
    {
        $cancelled = CancelledSubscription::fromStripe(Subscription::constructFrom([
            'id' => 'sub_1',
            'object' => 'subscription',
            'status' => 'canceled',
            'canceled_at' => 1801600000,
            'ended_at' => 1801681173,
            'cancellation_details' => ['comment' => null, 'feedback' => null, 'reason' => 'payment_failed'],
        ]));

        self::assertSame('sub_1', $cancelled->subscriptionId);
        self::assertSame(1801681173, $cancelled->endedAt?->getTimestamp());
        self::assertSame('payment_failed', $cancelled->reason);
    }

    public function testEndDateAndReasonMayBeMissing(): void
    {
        $cancelled = CancelledSubscription::fromStripe(Subscription::constructFrom([
            'id' => 'sub_1',
            'object' => 'subscription',
            'ended_at' => null,
            'cancellation_details' => null,
        ]));

        self::assertNull($cancelled->endedAt);
        self::assertNull($cancelled->reason);
    }
}
