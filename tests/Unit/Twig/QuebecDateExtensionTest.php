<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\QuebecDateExtension;
use PHPUnit\Framework\TestCase;

final class QuebecDateExtensionTest extends TestCase
{
    private static function plainSpaces(string $s): string
    {
        return (string) preg_replace('/\s+/u', ' ', $s);
    }

    public function testShowsUtcDatesInFrenchAtQuebecTime(): void
    {
        $extension = new QuebecDateExtension();

        // Winter: UTC-5, and the day changes. Summer: UTC-4.
        self::assertSame('1 janvier 2027 à 19 h 01', self::plainSpaces($extension->formatDateTime(new \DateTimeImmutable('2027-01-02 00:01', new \DateTimeZone('UTC')))));
        self::assertSame('5 juillet 2027 à 10 h 30', self::plainSpaces($extension->formatDateTime(new \DateTimeImmutable('2027-07-05 14:30', new \DateTimeZone('UTC')))));
    }

    public function testCanNameTheDayOfTheWeek(): void
    {
        $slot = new \DateTimeImmutable('2027-01-05 15:30', new \DateTimeZone('UTC'));

        self::assertSame('mardi 5 janvier 2027 à 10 h 30', self::plainSpaces(new QuebecDateExtension()->formatDateTime($slot, weekday: true)));
    }
}
