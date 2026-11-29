<?php

declare(strict_types=1);

namespace App\Dto;

use App\Config\PackageSlug;
use Symfony\Component\Validator\Constraints as Assert;

/** Admin « Nouveau devis » after a phone call: contact, package, amounts and message (spec §6.1). */
final class CreatePhoneQuoteRequest
{
    public function __construct(
        #[Assert\NotNull(message: 'Forfait requis.')]
        public ?PackageSlug $package = null,

        #[Assert\NotBlank]
        #[Assert\Length(max: 128)]
        public string $clientCompany = '',

        #[Assert\NotBlank]
        #[Assert\Length(min: 2, max: 128)]
        public string $clientName = '',

        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public string $clientEmail = '',

        #[Assert\NotBlank]
        #[Assert\Length(min: 6, max: 32)]
        public string $clientPhone = '',

        #[Assert\Choice(choices: ['fr', 'en'])]
        public string $locale = 'fr',

        #[Assert\NotBlank]
        #[Assert\Length(min: 10, max: 5000)]
        public string $projectDescription = '',

        /** Montant en cents CAD. */
        #[Assert\Positive(message: 'Le montant doit être positif.')]
        #[Assert\LessThanOrEqual(AcceptQuoteRequest::MAX_CENTS, message: 'Le montant ne peut pas dépasser 999 999,99 $.')]
        public int $totalOneShot = 0,

        /** Montant en cents CAD. */
        #[Assert\Positive(message: 'Le montant doit être positif.')]
        #[Assert\LessThanOrEqual(AcceptQuoteRequest::MAX_CENTS, message: 'Le montant ne peut pas dépasser 999 999,99 $.')]
        public int $totalMonthly = 0,

        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}
