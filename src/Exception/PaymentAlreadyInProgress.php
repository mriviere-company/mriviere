<?php

declare(strict_types=1);

namespace App\Exception;

/** The client already completed a Checkout session for this quote; its webhook has not been processed yet. */
final class PaymentAlreadyInProgress extends \DomainException
{
}
