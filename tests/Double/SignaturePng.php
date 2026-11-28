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
        imageline($image, 10, $height - 20, $width - 10, 20, (int) imagecolorallocate($image, 15, 42, 95));

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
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
