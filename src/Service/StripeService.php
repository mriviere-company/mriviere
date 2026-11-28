<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Payment\CheckoutGateway;
use App\Service\Payment\CheckoutSessionRef;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

final readonly class StripeService implements CheckoutGateway
{
    private StripeClient $client;

    public function __construct(
        string $stripeSecretKey,
    ) {
        $this->client = new StripeClient($stripeSecretKey);
    }

    public function createSession(array $params): CheckoutSessionRef
    {
        $session = $this->client->checkout->sessions->create($params);

        return new CheckoutSessionRef((string) $session->id, (string) $session->url);
    }

    public function openUrl(string $sessionId): ?string
    {
        try {
            $session = $this->client->checkout->sessions->retrieve($sessionId);
        } catch (InvalidRequestException) {
            return null;
        }

        return $session->status === 'open' && $session->url !== null ? (string) $session->url : null;
    }

    public function expire(string $sessionId): void
    {
        try {
            $this->client->checkout->sessions->expire($sessionId);
        } catch (InvalidRequestException) {
            // Session already complete, expired or unknown: nothing to expire.
        }
    }

    public function getClient(): StripeClient
    {
        return $this->client;
    }
}
