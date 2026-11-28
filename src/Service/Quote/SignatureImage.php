<?php

declare(strict_types=1);

namespace App\Service\Quote;

/** Validates the hand-drawn signature sent by the client as a PNG data URL. */
final class SignatureImage
{
    public const MAX_BYTES = 200_000;

    private const PREFIX = 'data:image/png;base64,';
    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    /**
     * @return string the canonical base64 of the PNG (without the data URL prefix)
     *
     * @throws \InvalidArgumentException when the value is not a PNG data URL of at most MAX_BYTES decoded bytes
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

        return base64_encode($bytes);
    }
}
