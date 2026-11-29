<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Service\Payment\CheckoutGateway;
use App\Service\Payment\CheckoutSessionRef;
use App\Service\Payment\CheckoutSessionState;

final class FakeCheckoutGateway implements CheckoutGateway
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    /** @var list<string> */
    public array $expired = [];

    /** @var array<string, string> open sessions: id => url */
    public array $open = [];

    /** @var list<string> sessions the client finished paying (webhook not processed yet) */
    public array $complete = [];

    public function createSession(array $params): CheckoutSessionRef
    {
        $this->created[] = $params;
        $n = count($this->created);
        $ref = new CheckoutSessionRef('cs_test_fake_' . $n, 'https://checkout.test/' . $n);
        $this->open[$ref->id] = $ref->url;

        return $ref;
    }

    /** Simulates the client paying the session on Stripe's page. */
    public function markComplete(string $sessionId): void
    {
        unset($this->open[$sessionId]);
        $this->complete[] = $sessionId;
    }

    public function sessionState(string $sessionId): CheckoutSessionState
    {
        if (isset($this->open[$sessionId])) {
            return CheckoutSessionState::open($this->open[$sessionId]);
        }

        return in_array($sessionId, $this->complete, true) ? CheckoutSessionState::complete() : CheckoutSessionState::gone();
    }

    public function expire(string $sessionId): void
    {
        $this->expired[] = $sessionId;
        unset($this->open[$sessionId]);
    }
}
