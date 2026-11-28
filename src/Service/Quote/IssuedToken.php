<?php

declare(strict_types=1);

namespace App\Service\Quote;

final readonly class IssuedToken
{
    public function __construct(
        public string $raw,
        public string $hash,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
