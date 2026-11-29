<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Service\Quote\SignatureImage;
use App\Tests\Double\SignaturePng;
use PHPUnit\Framework\TestCase;

final class SignatureImageTest extends TestCase
{
    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    private static function dataUrl(string $bytes): string
    {
        return 'data:image/png;base64,' . base64_encode($bytes);
    }

    public function testAcceptsSmallPng(): void
    {
        $base64 = SignaturePng::base64();

        self::assertSame($base64, SignatureImage::fromDataUrl('data:image/png;base64,' . $base64));
    }

    public function testAcceptsExactlyTheMaximumSize(): void
    {
        $bytes = SignaturePng::padded(SignatureImage::MAX_BYTES);
        self::assertSame(SignatureImage::MAX_BYTES, strlen($bytes));

        self::assertSame(base64_encode($bytes), SignatureImage::fromDataUrl(self::dataUrl($bytes)));
    }

    public function testRejectsOversizedImage(): void
    {
        $bytes = SignaturePng::padded(SignatureImage::MAX_BYTES + 1);

        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl(self::dataUrl($bytes));
    }

    public function testAcceptsTheMaximumDimensions(): void
    {
        $bytes = SignaturePng::bytes(SignatureImage::MAX_WIDTH, SignatureImage::MAX_HEIGHT);

        self::assertSame(base64_encode($bytes), SignatureImage::fromDataUrl(self::dataUrl($bytes)));
    }

    /** The front pad: 880 CSS px wide container (narrow), 180 px high, device pixel ratio capped at 2. */
    public function testAcceptsTheLargestPadExport(): void
    {
        $bytes = SignaturePng::bytes(1760, 360);

        self::assertSame(base64_encode($bytes), SignatureImage::fromDataUrl(self::dataUrl($bytes)));
    }

    public function testRejectsTooWideImage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl(self::dataUrl(SignaturePng::bytes(SignatureImage::MAX_WIDTH + 1, 100)));
    }

    public function testRejectsTooTallImage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl(self::dataUrl(SignaturePng::bytes(300, SignatureImage::MAX_HEIGHT + 1)));
    }

    public function testRejectsMagicBytesFollowedByGarbage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl(self::dataUrl(self::PNG_MAGIC . str_repeat("\0", 500)));
    }

    /** Valid header (getimagesize succeeds) but the pixel data cannot be decoded: dompdf would drop it. */
    public function testRejectsUndecodablePixelData(): void
    {
        $png = SignaturePng::bytes();
        $truncated = substr($png, 0, intdiv(strlen($png), 2));
        self::assertNotFalse(getimagesizefromstring($truncated), 'precondition: header still readable');

        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl(self::dataUrl($truncated));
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

    public function testRejectsGifBytesBehindAPngPrefix(): void
    {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();

        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl(self::dataUrl($gif));
    }

    public function testRejectsInvalidBase64(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignatureImage::fromDataUrl('data:image/png;base64,iVBORw0KGgo*@!');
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
