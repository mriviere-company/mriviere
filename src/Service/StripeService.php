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

        if ($session->url === null || $session->url === '') {
            throw new \RuntimeException('Stripe returned a Checkout session without a url.');
        }

        return new CheckoutSessionRef((string) $session->id, (string) $session->url);
    }

    public function openUrl(string $sessionId): ?string
    {
        try {
            $session = $this->client->checkout->sessions->retrieve($sessionId);
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() === 'resource_missing') {
                return null;
            }

            throw $e;
        }

        return $session->status === 'open' && $session->url !== null ? (string) $session->url : null;
    }

    public function expire(string $sessionId): void
    {
        try {
            $this->client->checkout->sessions->expire($sessionId);
        } catch (InvalidRequestException $e) {
            // Only acceptable when the session is no longer open (already complete or expired).
            try {
                $session = $this->client->checkout->sessions->retrieve($sessionId);
            } catch (InvalidRequestException) {
                throw $e;
            }
            if ($session->status === 'open') {
                throw $e;
            }
        }
    }

    public function getClient(): StripeClient
    {
        return $this->client;
    }
}
