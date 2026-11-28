<?php

declare(strict_types=1);

namespace App\Service\Quote;

use App\Entity\Package;
use App\Entity\Quote;
use App\Repository\QuoteSignatureRepository;
use App\Service\MailerService;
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
    ) {
    }

    public function accept(Quote $quote, Package $package, int $oneShotCents, int $monthlyCents, ?string $message): void
    {
        $now = $this->tokens->now();
        $issued = $this->tokens->issue();

        // Entity guards the transition first: nothing external happens on an invalid one.
        $quote->accept($package, $oneShotCents, $monthlyCents, $message, $issued->hash, $issued->expiresAt, $now);
        $this->signatures->findCurrentFor($quote)?->invalidate($now);
        $this->checkout->cancelOpenSession($quote);
        $this->em->flush();

        try {
            $this->mailer->sendQuoteAccepted($quote, $this->tokens->url($quote, $issued->raw));
        } catch (\Throwable $e) {
            $this->logger->error('Quote accepted email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);
        }
    }

    public function decline(Quote $quote, ?string $message): void
    {
        $quote->decline($message, $this->tokens->now());
        $this->checkout->cancelOpenSession($quote);
        $this->em->flush();

        try {
            $this->mailer->sendQuoteDeclined($quote);
        } catch (\Throwable $e) {
            $this->logger->error('Quote declined email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);
        }
    }
}
