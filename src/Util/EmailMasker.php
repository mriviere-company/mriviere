<?php

declare(strict_types=1);

namespace App\Util;

final class EmailMasker
{
    /** `jean.dupont@gmail.com` becomes `j•••@gmail.com`; anything without a usable local part becomes `•••`. */
    public static function mask(string $email): string
    {
        $at = mb_strrpos($email, '@');
        if ($at === false || $at < 1) {
            return '•••';
        }

        return mb_substr($email, 0, 1) . '•••' . mb_substr($email, $at);
    }
}
