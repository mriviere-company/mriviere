<?php

declare(strict_types=1);

namespace App\Util;

/** « m***@exemple.ca » : enough for the owner to recognise the address, nothing more. */
final class EmailMask
{
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }

        return mb_substr($email, 0, 1) . '***' . substr($email, $at);
    }
}
