<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Pdf;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Service\Pdf\SignedQuoteArchive;
use PHPUnit\Framework\TestCase;

final class SignedQuoteArchiveTest extends TestCase
{
    private string $dir;
    private SignedQuoteArchive $archive;
    private Quote $quote;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/signed-quotes-' . bin2hex(random_bytes(6));
        $this->archive = new SignedQuoteArchive($this->dir);
        $package = (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);
        $this->quote = new Quote($package, 'Foo', 'foo@example.com', '0612345678', 'Brief.');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testStoreThenRead(): void
    {
        $name = $this->archive->store($this->quote, '%PDF-1.7 first');

        self::assertMatchesRegularExpression(
            sprintf('/^%s-\d{14}-[0-9a-f]{8}\.pdf$/', preg_quote($this->quote->getId()->toRfc4122(), '/')),
            $name,
        );
        self::assertTrue($this->archive->exists($name));
        self::assertSame('%PDF-1.7 first', $this->archive->read($name));
        self::assertSame(0750, fileperms($this->dir) & 0777);
    }

    public function testTwoStoresNeverOverwrite(): void
    {
        $first = $this->archive->store($this->quote, 'one');
        $second = $this->archive->store($this->quote, 'two');

        self::assertNotSame($first, $second);
        self::assertSame('one', $this->archive->read($first));
        self::assertSame('two', $this->archive->read($second));
        self::assertCount(2, glob($this->dir . '/*.pdf') ?: []);
    }

    public function testReadRejectsTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->archive->read('../x.pdf');
    }

    public function testReadRejectsSubdirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->archive->read('sub/x.pdf');
    }

    /** A relative directory resolves against PHP's working directory (public/ under the web server). */
    public function testRejectsARelativeDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SignedQuoteArchive('var/signed-quotes');
    }

    public function testRejectsAnEmptyDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SignedQuoteArchive('');
    }

    public function testExistsIsFalseForMissingOrInvalidNames(): void
    {
        self::assertFalse($this->archive->exists('missing.pdf'));
        self::assertFalse($this->archive->exists('../etc/passwd'));
        self::assertFalse($this->archive->exists(''));
    }
}
