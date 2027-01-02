<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Payment;

use App\Service\Payment\FailedInvoice;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Stripe\Invoice;

final class FailedInvoiceTest extends TestCase
{
    /** @param array<string, mixed> $values */
    private function invoice(array $values): Invoice
    {
        return Invoice::constructFrom($values + [
            'id' => 'in_123',
            'object' => 'invoice',
            'amount_due' => 7900,
            'attempt_count' => 2,
            'next_payment_attempt' => 1801681173,
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/acct_1/test',
        ]);
    }

    public function testReadsTheSubscriptionUnderParent(): void
    {
        $failed = FailedInvoice::fromStripe($this->invoice([
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_new']],
        ]));

        self::assertNotNull($failed);
        self::assertSame('sub_new', $failed->subscriptionId);
        self::assertSame(7900, $failed->amountDueCents);
        self::assertSame(2, $failed->attemptCount);
        self::assertSame(1801681173, $failed->nextAttemptAt?->getTimestamp());
        self::assertSame('https://invoice.stripe.com/i/acct_1/test', $failed->invoiceUrl);
    }

    /** API versions before 2025-03-31 put the subscription id at the root of the invoice. */
    public function testReadsTheSubscriptionAtTheRootForOlderApiVersions(): void
    {
        self::assertSame('sub_old', FailedInvoice::fromStripe($this->invoice(['subscription' => 'sub_old']))?->subscriptionId);
    }

    public function testIgnoresAnInvoiceWithoutSubscription(): void
    {
        self::assertNull(FailedInvoice::fromStripe($this->invoice(['parent' => null])));
    }

    #[TestWith(['subscription_create', true])]
    #[TestWith(['subscription_cycle', false])]
    #[TestWith([null, false])]
    public function testTellsTheFirstPaymentFromARenewal(?string $billingReason, bool $expected): void
    {
        $failed = FailedInvoice::fromStripe($this->invoice(['subscription' => 'sub_1', 'billing_reason' => $billingReason]));

        self::assertSame($expected, $failed?->firstPayment);
    }

    public function testLastAttemptHasNoNextDate(): void
    {
        $failed = FailedInvoice::fromStripe($this->invoice(['subscription' => 'sub_1', 'next_payment_attempt' => null, 'hosted_invoice_url' => null]));

        self::assertNotNull($failed);
        self::assertNull($failed->nextAttemptAt);
        self::assertNull($failed->invoiceUrl);
    }
}
