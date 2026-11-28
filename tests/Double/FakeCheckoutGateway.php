<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Service\Payment\CheckoutGateway;
use App\Service\Payment\CheckoutSessionRef;

final class FakeCheckoutGateway implements CheckoutGateway
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    /** @var list<string> */
    public array $expired = [];

    /** @var array<string, string> */
    public array $open = [];

    public function createSession(array $params): CheckoutSessionRef
    {
        $this->created[] = $params;
        $n = count($this->created);
        $ref = new CheckoutSessionRef('cs_test_fake_' . $n, 'https://checkout.test/' . $n);
        $this->open[$ref->id] = $ref->url;

        return $ref;
    }

    public function openUrl(string $sessionId): ?string
    {
        return $this->open[$sessionId] ?? null;
    }

    public function expire(string $sessionId): void
    {
        $this->expired[] = $sessionId;
        unset($this->open[$sessionId]);
    }
}
