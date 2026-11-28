<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class MoneyExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('cad', $this->formatCad(...))];
    }

    public function formatCad(int $cents, string $locale = 'fr'): string
    {
        $decimals = $cents % 100 === 0 ? 0 : 2;
        $value = $cents / 100;

        if ($locale === 'en') {
            return '$' . number_format($value, $decimals, '.', ',') . ' CAD';
        }

        return number_format($value, $decimals, ',', ' ') . ' $ CAD';
    }
}
