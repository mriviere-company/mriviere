<?php

declare(strict_types=1);

namespace App\Tests\Double;

/** Builds a small RGBA PNG like the one a signature canvas exports (transparent background, one stroke). */
final class SignaturePng
{
    public static function bytes(int $width = 300, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesetthickness($image, 3);
        imageline($image, 10, max(0, $height - 20), max(0, $width - 10), min($height - 1, 20), (int) imagecolorallocate($image, 15, 42, 95));

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * A valid, decodable PNG of exactly $totalBytes bytes: the signature padded with a tEXt chunk
     * inserted before IEND.
     */
    public static function padded(int $totalBytes): string
    {
        $png = self::bytes();
        $iend = substr($png, -12);
        $dataLength = $totalBytes - strlen($png) - 12;
        if ($dataLength < 8) {
            throw new \LogicException('Target size too small to pad.');
        }
        $data = 'Comment' . "\0" . str_repeat('x', $dataLength - 8);
        $chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));

        return substr($png, 0, -12) . $chunk . $iend;
    }

    public static function base64(): string
    {
        return base64_encode(self::bytes());
    }

    public static function dataUrl(): string
    {
        return 'data:image/png;base64,' . self::base64();
    }
}
