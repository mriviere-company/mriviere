<?php

declare(strict_types=1);

namespace App\Service\Quote;

use App\Config\QuoteOrigin;
use App\Dto\CreatePhoneQuoteRequest;
use App\Entity\Package;
use App\Entity\Quote;
use App\Exception\RecipientUnsubscribed;
use App\Service\MailerService;
use App\Service\Unsubscribe\UnsubscribeList;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/** Creates a quote straight in « accepted » after a phone call, then emails it (spec §6.2). */
final readonly class PhoneQuoteIssuer
{
    public function __construct(
        private PaymentLinkTokens $tokens,
        private MailerService $mailer,
        private UnsubscribeList $unsubscribe,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{quote: Quote, mailSent: bool}
     *
     * @throws RecipientUnsubscribed when the address opted out: nothing is created
     */
    public function issue(CreatePhoneQuoteRequest $dto, Package $package): array
    {
        $since = $this->unsubscribe->unsubscribedAt($dto->clientEmail);
        if ($since !== null) {
            throw new RecipientUnsubscribed($since);
        }
        $message = $dto->message === null ? null : trim($dto->message);
        [$quote, $issued] = $this->em->wrapInTransaction(function () use ($dto, $package, $message): array {
            $quote = new Quote($package, trim($dto->clientName), trim($dto->clientEmail), trim($dto->clientPhone), trim($dto->projectDescription));
            $quote->setClientCompany(trim($dto->clientCompany))->setLocale($dto->locale)->setOrigin(QuoteOrigin::Phone);
            $now = $this->tokens->now();
            $issued = $this->tokens->issue();
            $quote->accept($package, $dto->totalOneShot, $dto->totalMonthly, $message === '' ? null : $message, $issued->hash, $issued->expiresAt, $now);
            $this->em->persist($quote);
            $this->em->flush();

            return [$quote, $issued];
        });

        try {
            $this->mailer->sendQuoteAccepted($quote, $this->tokens->url($quote, $issued->raw), $this->unsubscribe->linkFor($quote));
        } catch (\Throwable $e) {
            $this->logger->error('Phone quote email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);

            return ['quote' => $quote, 'mailSent' => false];
        }

        return ['quote' => $quote, 'mailSent' => true];
    }
}
