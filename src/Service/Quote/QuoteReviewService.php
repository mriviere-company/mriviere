<?php

declare(strict_types=1);

namespace App\Service\Quote;

use App\Config\QuoteOrigin;
use App\Entity\Package;
use App\Entity\Quote;
use App\Exception\RecipientUnsubscribed;
use App\Repository\QuoteSignatureRepository;
use App\Service\MailerService;
use App\Service\Unsubscribe\UnsubscribeList;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/** Admin review of a quote request: accept (or re-accept with changes) or decline. */
final readonly class QuoteReviewService
{
    public function __construct(
        private QuoteCheckoutService $checkout,
        private PaymentLinkTokens $tokens,
        private MailerService $mailer,
        private QuoteSignatureRepository $signatures,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private UnsubscribeList $unsubscribe,
    ) {
    }

    /**
     * @return bool whether the acceptance email went out: the raw payment-link token exists only
     *              in that email, so the admin must re-validate (new link) when it did not
     *
     * @throws RecipientUnsubscribed when the address opted out: the quote is left untouched
     */
    public function accept(Quote $quote, Package $package, int $oneShotCents, int $monthlyCents, ?string $message): bool
    {
        $issued = $this->em->wrapInTransaction(function () use ($quote, $package, $oneShotCents, $monthlyCents, $message): IssuedToken {
            // Row lock: serialises with a concurrent client signature or checkout.
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);
            $since = $this->unsubscribe->blockedSince($quote);
            if ($since !== null) {
                throw new RecipientUnsubscribed($since);
            }
            $now = $this->tokens->now();
            $issued = $this->tokens->issue();

            // Entity guards the transition first: nothing external happens on an invalid one.
            $quote->accept($package, $oneShotCents, $monthlyCents, $message, $issued->hash, $issued->expiresAt, $now);
            $this->signatures->findCurrentFor($quote)?->invalidate($now);
            $this->checkout->cancelOpenSession($quote);
            $this->em->flush();

            return $issued;
        });

        try {
            $this->mailer->sendQuoteAccepted($quote, $this->tokens->url($quote, $issued->raw), $this->unsubscribe->linkFor($quote));
        } catch (\Throwable $e) {
            $this->logger->error('Quote accepted email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);

            return false;
        }

        return true;
    }

    public function decline(Quote $quote, ?string $message): void
    {
        $this->em->wrapInTransaction(function () use ($quote, $message): void {
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);
            $quote->decline($message, $this->tokens->now());
            $this->checkout->cancelOpenSession($quote);
            $this->em->flush();
        });

        // A phone quote is closed silently (the prospect said no on the phone: « je ne peux pas
        // donner suite à votre demande » would be wrong), and an address that opted out gets nothing.
        if ($quote->getOrigin() === QuoteOrigin::Phone || $this->unsubscribe->blockedSince($quote) !== null) {
            return;
        }

        try {
            $this->mailer->sendQuoteDeclined($quote);
        } catch (\Throwable $e) {
            $this->logger->error('Quote declined email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);
        }
    }
}
