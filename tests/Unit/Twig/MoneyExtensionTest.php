<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\MoneyExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyExtensionTest extends TestCase
{
    /** @return iterable<string, array{int, string, string}> */
    public static function cases(): iterable
    {
        yield 'fr cents' => [29950, 'fr', '299,50 $ CAD'];
        yield 'fr whole' => [39900, 'fr', '399 $ CAD'];
        yield 'fr thousands' => [129950, 'fr', '1 299,50 $ CAD'];
        yield 'en cents' => [29950, 'en', '$299.50 CAD'];
        yield 'en thousands whole' => [129900, 'en', '$1,299 CAD'];
        yield 'unknown locale' => [29950, 'de', '299,50 $ CAD'];
    }

    #[DataProvider('cases')]
    public function testFormatsCad(int $cents, string $locale, string $expected): void
    {
        self::assertSame($expected, (new MoneyExtension())->formatCad($cents, $locale));
    }
}
