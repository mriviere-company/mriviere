<?php

declare(strict_types=1);

namespace App\Config;

/** Where a quote comes from: the public form, or Matthieu's admin after a phone call. */
enum QuoteOrigin: string
{
    case Web = 'web';
    case Phone = 'phone';
}
