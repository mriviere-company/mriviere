<?php

declare(strict_types=1);

namespace App\Exception;

/** The client's address opted out of quote emails (CASL): no quote email may go to it. */
final class RecipientUnsubscribed extends \DomainException
{
    public function __construct(public readonly \DateTimeImmutable $since)
    {
        parent::__construct(sprintf('The address unsubscribed on %s.', $since->format(\DateTimeInterface::ATOM)));
    }
}
