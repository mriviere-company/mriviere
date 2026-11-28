<?php

declare(strict_types=1);

namespace App\Service\Quote;

use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Exception\InvalidPaymentLink;
use App\Exception\InvalidQuoteTransition;
use App\Exception\PaymentLinkExpired;
use App\Service\Legal\Cgv;
use App\Service\Legal\CgvProvider;
use App\Service\MailerService;
use App\Service\Pdf\SignedQuoteArchive;
use App\Service\Pdf\SignedQuotePdfRenderer;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/** Client e-signature of an accepted quote: proof record, signed PDF archived and emailed, status `signed`. */
final readonly class QuoteSignatureService
{
    private const NAME_MIN = 2;
    private const NAME_MAX = 128;

    public function __construct(
        private PaymentLinkTokens $tokens,
        private CgvProvider $cgvProvider,
        private SignedQuotePdfRenderer $renderer,
        private SignedQuoteArchive $archive,
        private MailerService $mailer,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Checks: token, then status, then expiry; then consent, name and drawn signature.
     *
     * @throws InvalidPaymentLink|InvalidQuoteTransition|PaymentLinkExpired|\InvalidArgumentException
     */
    public function sign(
        Quote $quote,
        string $rawToken,
        string $signerName,
        bool $accepted,
        string $signatureDataUrl,
        string $ip,
        string $userAgent,
    ): QuoteSignature {
        /** @var array{0: QuoteSignature, 1: string} $result */
        $result = $this->em->wrapInTransaction(function () use ($quote, $rawToken, $signerName, $accepted, $signatureDataUrl, $ip, $userAgent): array {
            // Row lock: a concurrent request waits here, then sees the up-to-date state.
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);

            if (!$this->tokens->matches($quote, $rawToken)) {
                throw new InvalidPaymentLink('Invalid payment link.');
            }
            if ($quote->getStatus() !== QuoteStatus::Accepted) {
                throw InvalidQuoteTransition::from($quote->getStatus(), 'sign');
            }
            $now = $this->tokens->now();
            if ($quote->isPaymentLinkExpired($now)) {
                throw new PaymentLinkExpired('Payment link expired.');
            }
            if ($accepted !== true) {
                throw new \InvalidArgumentException('The quote and the terms must be accepted.');
            }
            $signerName = trim($signerName);
            $length = mb_strlen($signerName);
            if ($length < self::NAME_MIN || $length > self::NAME_MAX) {
                throw new \InvalidArgumentException(sprintf('The signer name must be %d to %d characters long.', self::NAME_MIN, self::NAME_MAX));
            }
            $signatureBase64 = SignatureImage::fromDataUrl($signatureDataUrl);

            $locale = $quote->getLocale();
            $cgv = $this->cgvProvider->forLocale($locale);
            $signature = new QuoteSignature(
                $quote,
                $signerName,
                $signatureBase64,
                $quote->getClientEmail(),
                $ip,
                $userAgent,
                $cgv->version,
                $locale,
                $this->contentHash($quote, $signerName, $locale, $cgv),
                $now,
            );

            $pdf = $this->renderer->render($quote, $signature, $cgv);
            $signature->attachPdf($this->archive->store($quote, $pdf), hash('sha256', $pdf));
            $quote->markSigned();
            // Persisted only once the PDF is archived: a rendering or disk failure leaves nothing pending in the unit of work.
            $this->em->persist($signature);
            $this->em->flush();

            return [$signature, $pdf];
        });
        [$signature, $pdf] = $result;

        // Emails only once the transaction is committed and the row lock released.
        try {
            $this->mailer->sendQuoteSignedToClient($quote, $signature, $pdf, $this->tokens->url($quote, $rawToken));
        } catch (\Throwable $e) {
            $this->logger->error('Quote signed client email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);
        }
        try {
            $this->mailer->sendQuoteSignedToAdmin($quote, $signature, $pdf);
        } catch (\Throwable $e) {
            $this->logger->error('Quote signed admin email failed.', ['quote' => (string) $quote->getId(), 'exception' => $e]);
        }

        return $signature;
    }

    /** SHA-256 of what the client signed: the quote data and the full text of the accepted CGV. */
    private function contentHash(Quote $quote, string $signerName, string $locale, Cgv $cgv): string
    {
        $package = $quote->getPackage();

        return hash('sha256', json_encode([
            'quoteId' => $quote->getId()->toRfc4122(),
            'package' => $package->getSlug()->value,
            'maxPages' => $package->getMaxPages(),
            'totalOneShot' => $quote->getTotalOneShotCents(),
            'totalMonthly' => $quote->getTotalMonthlyCents(),
            'deposit' => $quote->getDepositCents(),
            'adminMessage' => $quote->getAdminMessage(),
            'clientName' => $quote->getClientName(),
            'clientEmail' => $quote->getClientEmail(),
            'signerName' => $signerName,
            'locale' => $locale,
            'cgvVersion' => $cgv->version,
            'cgvText' => $cgv->plainText(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
