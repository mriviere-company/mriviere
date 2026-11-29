<?php

declare(strict_types=1);

namespace App\Service\Payment;

interface CheckoutGateway
{
    /**
     * @param array<string, mixed> $params
     */
    public function createSession(array $params): CheckoutSessionRef;

    /**
     * Current state of a session: open (with its URL), complete (paid, webhook possibly pending)
     * or gone (expired or unknown to the account).
     */
    public function sessionState(string $sessionId): CheckoutSessionState;

    /** Expires an open session. A session that is already closed or unknown is left as is. */
    public function expire(string $sessionId): void;
}
