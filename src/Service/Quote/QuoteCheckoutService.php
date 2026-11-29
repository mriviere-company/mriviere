<?php

declare(strict_types=1);

namespace App\Service\Quote;

use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Exception\InvalidPaymentLink;
use App\Exception\InvalidQuoteTransition;
use App\Exception\PaymentAlreadyInProgress;
use App\Exception\PaymentLinkExpired;
use App\Service\Payment\CheckoutGateway;
use App\Service\Payment\CheckoutSessionParams;
use App\Service\Payment\CheckoutSessionStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class QuoteCheckoutService
{
    public function __construct(
        private CheckoutGateway $gateway,
        private CheckoutSessionParams $params,
        private PaymentLinkTokens $tokens,
        private EntityManagerInterface $em,
        private string $publicBaseUrl,
    ) {
    }

    /**
     * Returns the URL of the single open Checkout session of a signed quote,
     * creating it when none is open. Checks: token, then status, then expiry.
     *
     * @throws PaymentAlreadyInProgress when the stored session is already paid but its webhook
     *                                  has not landed: a new session would charge the client twice
     */
    public function checkoutUrl(Quote $quote, string $rawToken): string
    {
        return $this->em->wrapInTransaction(function () use ($quote, $rawToken): string {
            // Row lock: a concurrent request waits here, then sees the up-to-date state.
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);

            if (!$this->tokens->matches($quote, $rawToken)) {
                throw new InvalidPaymentLink('Invalid payment link.');
            }
            if ($quote->getStatus() !== QuoteStatus::Signed) {
                throw InvalidQuoteTransition::from($quote->getStatus(), 'pay');
            }
            if ($quote->isPaymentLinkExpired($this->tokens->now())) {
                throw new PaymentLinkExpired('Payment link expired.');
            }

            $storedId = $quote->getStripeCheckoutSessionId();
            if ($storedId !== null) {
                $state = $this->gateway->sessionState($storedId);
                if ($state->status === CheckoutSessionStatus::Open && $state->url !== null) {
                    return $state->url;
                }
                if ($state->status === CheckoutSessionStatus::Complete) {
                    throw new PaymentAlreadyInProgress('A payment for this quote is being confirmed.');
                }
            }

            $successUrl = sprintf(
                '%s/devis/confirmation/%s?locale=%s',
                rtrim($this->publicBaseUrl, '/'),
                $quote->getId()->toRfc4122(),
                $quote->getLocale(),
            );
            $cancelUrl = $this->tokens->url($quote, $rawToken);

            $session = $this->gateway->createSession($this->params->build($quote, $successUrl, $cancelUrl));
            $quote->setStripeCheckoutSessionId($session->id);
            $this->em->flush();

            return $session->url;
        });
    }

    /**
     * Expires the stored session if it is still open, then forgets it. A completed session
     * (client paid, webhook pending) is neither expired nor forgotten: the late webhook still
     * matches it and records the payment with an alert. The caller flushes.
     */
    public function cancelOpenSession(Quote $quote): void
    {
        $sessionId = $quote->getStripeCheckoutSessionId();
        if ($sessionId === null) {
            return;
        }

        $status = $this->gateway->sessionState($sessionId)->status;
        if ($status === CheckoutSessionStatus::Complete) {
            return;
        }
        if ($status === CheckoutSessionStatus::Open) {
            $this->gateway->expire($sessionId);
        }
        $quote->clearCheckoutSession();
    }
}
