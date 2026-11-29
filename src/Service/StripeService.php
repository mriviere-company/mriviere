<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Payment\CheckoutGateway;
use App\Service\Payment\CheckoutSessionRef;
use App\Service\Payment\CheckoutSessionState;
use App\Service\Payment\CheckoutSessionStatus;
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

    public function sessionState(string $sessionId): CheckoutSessionState
    {
        try {
            $session = $this->client->checkout->sessions->retrieve($sessionId);
        } catch (InvalidRequestException $e) {
            if (self::isMissing($e)) {
                return CheckoutSessionState::gone();
            }

            throw $e;
        }

        $url = $session->url;

        return match (true) {
            $session->status === 'open' && is_string($url) && $url !== '' => CheckoutSessionState::open($url),
            $session->status === 'complete' => CheckoutSessionState::complete(),
            default => CheckoutSessionState::gone(),
        };
    }

    public function expire(string $sessionId): void
    {
        try {
            $this->client->checkout->sessions->expire($sessionId);
        } catch (InvalidRequestException $e) {
            // Unknown to this account (test-mode id with live keys…): nothing to expire.
            if (self::isMissing($e)) {
                return;
            }
            // Otherwise only acceptable when the session is no longer open (already complete or expired).
            if ($this->sessionState($sessionId)->status === CheckoutSessionStatus::Open) {
                throw $e;
            }
        }
    }

    public function getClient(): StripeClient
    {
        return $this->client;
    }

    private static function isMissing(InvalidRequestException $e): bool
    {
        return $e->getStripeCode() === 'resource_missing';
    }
}
