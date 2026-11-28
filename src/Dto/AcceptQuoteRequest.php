<?php

declare(strict_types=1);

namespace App\Dto;

use App\Config\PackageSlug;
use Symfony\Component\Validator\Constraints as Assert;

final class AcceptQuoteRequest
{
    public function __construct(
        #[Assert\NotNull(message: 'Forfait requis.')]
        public ?PackageSlug $package = null,

        /** Montant en cents CAD. */
        #[Assert\Positive(message: 'Le montant doit être positif.')]
        public int $totalOneShot = 0,

        /** Montant en cents CAD. */
        #[Assert\Positive(message: 'Le montant doit être positif.')]
        public int $totalMonthly = 0,

        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}
