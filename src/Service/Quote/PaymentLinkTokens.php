<?php

declare(strict_types=1);

namespace App\Service\Quote;

use App\Entity\Quote;
use Psr\Clock\ClockInterface;

final readonly class PaymentLinkTokens
{
    public function __construct(
        private ClockInterface $clock,
        private string $publicBaseUrl,
    ) {
    }

    public function issue(): IssuedToken
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return new IssuedToken($raw, hash('sha256', $raw), $this->now()->modify('+30 days'));
    }

    public function matches(Quote $quote, string $raw): bool
    {
        $stored = $quote->getPaymentTokenHash();
        if ($stored === null || $raw === '') {
            return false;
        }

        return hash_equals($stored, hash('sha256', $raw));
    }

    public function url(Quote $quote, string $raw): string
    {
        return sprintf(
            '%s/devis/paiement/%s?t=%s&locale=%s',
            rtrim($this->publicBaseUrl, '/'),
            $quote->getId()->toRfc4122(),
            $raw,
            $quote->getLocale(),
        );
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }
}
