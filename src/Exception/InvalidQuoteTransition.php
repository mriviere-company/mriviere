<?php

declare(strict_types=1);

namespace App\Exception;

use App\Config\QuoteStatus;

final class InvalidQuoteTransition extends \DomainException
{
    public static function from(QuoteStatus $current, string $action): self
    {
        return new self(sprintf('Cannot %s a quote in status "%s".', $action, $current->value));
    }
}
