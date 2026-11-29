<?php

declare(strict_types=1);

namespace App\Service\Quote;

/** Validates the hand-drawn signature sent by the client as a PNG data URL. */
final class SignatureImage
{
    public const MAX_BYTES = 200_000;
    /** Pixel caps: the front pad exports at most ~1760×360 (880 px container × DPR 2). */
    public const MAX_WIDTH = 2000;
    public const MAX_HEIGHT = 1000;

    private const PREFIX = 'data:image/png;base64,';
    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    /**
     * @return string the canonical base64 of the PNG (without the data URL prefix)
     *
     * @throws \InvalidArgumentException when the value is not a decodable PNG data URL of at most
     *                                   MAX_BYTES decoded bytes and MAX_WIDTH × MAX_HEIGHT pixels
     */
    public static function fromDataUrl(string $dataUrl): string
    {
        if (!str_starts_with($dataUrl, self::PREFIX)) {
            throw new \InvalidArgumentException('The signature must be a PNG data URL.');
        }

        $base64 = substr($dataUrl, strlen(self::PREFIX));
        // Cheap bound before decoding: 4 base64 characters per 3 bytes.
        if (strlen($base64) > intdiv(self::MAX_BYTES + 2, 3) * 4) {
            throw new \InvalidArgumentException('The signature image is too large.');
        }

        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            throw new \InvalidArgumentException('The signature image is not valid base64.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The signature image is too large.');
        }
        if (!str_starts_with($bytes, self::PNG_MAGIC)) {
            throw new \InvalidArgumentException('The signature image is not a PNG.');
        }

        // Header first: the dimensions are checked before any pixel is allocated.
        [$width, $height] = self::pngDimensions($bytes);
        if ($width < 1 || $height < 1 || $width > self::MAX_WIDTH || $height > self::MAX_HEIGHT) {
            throw new \InvalidArgumentException('The signature image dimensions are out of bounds.');
        }

        // Full decode: dompdf silently drops a PNG it cannot read, which would leave
        // a signed PDF without its signature.
        if (!self::decodes($bytes)) {
            throw new \InvalidArgumentException('The signature image cannot be decoded.');
        }

        return base64_encode($bytes);
    }

    /**
     * @return array{int, int} width and height read from the PNG header
     *
     * @throws \InvalidArgumentException when the header is not a readable PNG header
     */
    private static function pngDimensions(string $bytes): array
    {
        // GD reports corrupt input through its return value; its warnings are muted.
        set_error_handler(static fn (): bool => true);
        try {
            $info = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if ($info === false || $info[2] !== IMAGETYPE_PNG) {
            throw new \InvalidArgumentException('The signature image is not a PNG.');
        }

        return [$info[0], $info[1]];
    }

    private static function decodes(string $bytes): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return imagecreatefromstring($bytes) !== false;
        } finally {
            restore_error_handler();
        }
    }
}
