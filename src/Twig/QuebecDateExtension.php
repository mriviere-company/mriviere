<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/** Dates of the admin emails: stored in UTC, shown in French at Québec time. */
final class QuebecDateExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('quebec_datetime', $this->formatDateTime(...))];
    }

    /** `mardi 5 janvier 2027 à 10 h 30` with $weekday, `5 janvier 2027 à 10 h 30` without. */
    public function formatDateTime(\DateTimeInterface $date, bool $weekday = false): string
    {
        $dateType = $weekday ? \IntlDateFormatter::FULL : \IntlDateFormatter::LONG;

        return (string) new \IntlDateFormatter('fr_CA', $dateType, \IntlDateFormatter::SHORT, 'America/Toronto')->format($date);
    }
}
