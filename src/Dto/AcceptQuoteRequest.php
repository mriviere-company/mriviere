<?php

declare(strict_types=1);

namespace App\Dto;

use App\Config\PackageSlug;
use Symfony\Component\Validator\Constraints as Assert;

final class AcceptQuoteRequest
{
    /** Stripe's maximum unit_amount (8 digits). */
    public const MAX_CENTS = 99_999_999;

    public function __construct(
        #[Assert\NotNull(message: 'Forfait requis.')]
        public ?PackageSlug $package = null,

        /** Montant en cents CAD. */
        #[Assert\Positive(message: 'Le montant doit être positif.')]
        #[Assert\LessThanOrEqual(self::MAX_CENTS, message: 'Le montant ne peut pas dépasser 999 999,99 $.')]
        public int $totalOneShot = 0,

        /** Montant en cents CAD. */
        #[Assert\Positive(message: 'Le montant doit être positif.')]
        #[Assert\LessThanOrEqual(self::MAX_CENTS, message: 'Le montant ne peut pas dépasser 999 999,99 $.')]
        public int $totalMonthly = 0,

        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}
