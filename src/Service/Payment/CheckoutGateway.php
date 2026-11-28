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
     * URL of the session if it is still open, null otherwise (closed or unknown).
     */
    public function openUrl(string $sessionId): ?string;

    public function expire(string $sessionId): void;
}
