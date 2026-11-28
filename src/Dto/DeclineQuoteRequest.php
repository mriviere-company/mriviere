<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class DeclineQuoteRequest
{
    public function __construct(
        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}
