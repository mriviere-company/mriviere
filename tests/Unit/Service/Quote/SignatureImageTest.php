<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Service\Quote\SignatureImage;
use App\Tests\Double\SignaturePng;
use PHPUnit\Framework\TestCase;

final class SignatureImageTest extends TestCase
{
    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function testAcceptsSmallPng(): void
    {
        $base64 = SignaturePng::base64();

        self::assertSame($base64, SignatureImage::fromDataUrl('data:image/png;base64,' . $base64));
    }

    public function testAcceptsExactlyTheMaximumSize(): void
    {
        $bytes = self::PNG_MAGIC . str_repeat("\0", 200_000 - 8);

        self::assertSame(base64_encode($bytes), SignatureImage::fromDataUrl('data:image/png;base64,' . base64_encode($bytes)));
    }

    public function testRejectsJpegDataUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('data:image/jpeg;base64,' . SignaturePng::base64());
    }

    public function testRejectsNonPngBytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('data:image/png;base64,' . base64_encode('hello'));
    }

    public function testRejectsInvalidBase64(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('data:image/png;base64,iVBORw0KGgo*@!');
    }

    public function testRejectsOversizedImage(): void
    {
        $bytes = self::PNG_MAGIC . str_repeat("\0", 200_001 - 8);

        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('data:image/png;base64,' . base64_encode($bytes));
    }

    public function testRejectsEmptyString(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('');
    }

    public function testRejectsPrefixWithoutPayload(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('data:image/png;base64,');
    }
}
