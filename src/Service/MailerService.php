<?php

declare(strict_types=1);

namespace App\Service;

use App\Config\QuoteOrigin;
use App\Entity\CallbackRequest;
use App\Entity\ContactMessage;
use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Service\Payment\CancelledSubscription;
use App\Service\Payment\FailedInvoice;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

final readonly class MailerService
{
    public function __construct(
        private MailerInterface $mailer,
        private string $fromEmail,
        private string $adminEmail,
        private string $publicBaseUrl,
    ) {
    }

    public function sendContactNotification(ContactMessage $msg): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->replyTo(new Address($msg->getEmail(), $msg->getName()))
            ->subject(sprintf('Nouveau message de %s', $msg->getName()))
            ->htmlTemplate('emails/contact_admin.html.twig')
            ->textTemplate('emails/contact_admin.txt.twig')
            ->context(['message' => $msg]);

        $this->mailer->send($email);
    }

    public function sendQuoteClientReceipt(Quote $quote): void
    {
        $isEnglish = $quote->getLocale() === 'en';
        $subject = $isEnglish
            ? 'Your quote request — rivierematthieu.com'
            : 'Votre demande de devis — rivierematthieu.com';
        $suffix = $isEnglish ? '_en' : '';

        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'Matthieu Rivière'))
            ->to(new Address($quote->getClientEmail(), $quote->getClientName()))
            ->subject($subject)
            ->htmlTemplate("emails/quote_client{$suffix}.html.twig")
            ->textTemplate("emails/quote_client{$suffix}.txt.twig")
            ->context(['quote' => $quote]);

        $this->mailer->send($email);
    }

    public function sendQuoteAdminNotification(Quote $quote): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->replyTo(new Address($quote->getClientEmail(), $quote->getClientName()))
            ->subject(sprintf('Nouveau devis %s — %s', $quote->getPackage()->getSlug()->value, $quote->getClientName()))
            ->htmlTemplate('emails/quote_admin.html.twig')
            ->textTemplate('emails/quote_admin.txt.twig')
            ->context(['quote' => $quote, 'adminUrl' => $this->adminUrl($quote)]);

        $this->mailer->send($email);
    }

    public function sendCallbackNotification(CallbackRequest $cb): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->subject(sprintf('Demande de rappel — %s', $cb->getName()))
            ->htmlTemplate('emails/callback_admin.html.twig')
            ->textTemplate('emails/callback_admin.txt.twig')
            ->context(['callback' => $cb]);

        // Reply-to seulement si le client a laissé un email — il est optionnel
        // car la demande est avant tout pour un appel téléphonique.
        if ($cb->getEmail() !== '') {
            $email->replyTo(new Address($cb->getEmail(), $cb->getName()));
        }

        $this->mailer->send($email);
    }

    /** Validated quote with its payment link: « Suite à notre appel » for phone quotes, « devis validé » otherwise. */
    public function sendQuoteAccepted(Quote $quote, string $paymentUrl, string $unsubscribeUrl): void
    {
        $isEnglish = $quote->getLocale() === 'en';
        $suffix = $isEnglish ? '_en' : '';
        $phone = $quote->getOrigin() === QuoteOrigin::Phone;
        $template = $phone ? 'quote_phone' : 'quote_accepted';
        $subject = match (true) {
            $phone && $isEnglish => 'Your quote — rivierematthieu.com',
            $phone => 'Votre devis — rivierematthieu.com',
            $isEnglish => 'Your quote is approved — rivierematthieu.com',
            default => 'Votre devis est validé — rivierematthieu.com',
        };
        $email = $this->clientEmail($quote)
            ->subject($subject)
            ->htmlTemplate("emails/{$template}{$suffix}.html.twig")
            ->textTemplate("emails/{$template}{$suffix}.txt.twig")
            ->context([
                'quote' => $quote,
                'paymentUrl' => $paymentUrl,
                'expiresAt' => $this->formatExpiry($quote),
                'unsubscribeUrl' => $unsubscribeUrl,
            ]);

        $this->mailer->send($email);
    }

    /** Tells Matthieu an address opted out (CASL), so he also stops calling it. */
    public function sendUnsubscribeNotification(string $email, \DateTimeImmutable $at): void
    {
        $message = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->subject(sprintf('Désabonnement — %s', $email))
            ->htmlTemplate('emails/unsubscribe_admin.html.twig')
            ->textTemplate('emails/unsubscribe_admin.txt.twig')
            ->context(['address' => $email, 'unsubscribedAt' => $at]);

        $this->mailer->send($message);
    }

    public function sendQuoteDeclined(Quote $quote): void
    {
        $suffix = $quote->getLocale() === 'en' ? '_en' : '';
        $email = $this->clientEmail($quote)
            ->subject($suffix === '_en' ? 'Your quote request — rivierematthieu.com' : 'Votre demande de devis — rivierematthieu.com')
            ->htmlTemplate("emails/quote_declined{$suffix}.html.twig")
            ->textTemplate("emails/quote_declined{$suffix}.txt.twig")
            ->context(['quote' => $quote]);

        $this->mailer->send($email);
    }

    public function sendQuoteSignedToClient(Quote $quote, QuoteSignature $signature, string $pdfBytes, string $paymentUrl): void
    {
        $isEnglish = $quote->getLocale() === 'en';
        $suffix = $isEnglish ? '_en' : '';
        $short = $this->shortId($quote);
        $email = $this->clientEmail($quote)
            ->subject($isEnglish ? 'Your signed quote — rivierematthieu.com' : 'Votre devis signé — rivierematthieu.com')
            ->htmlTemplate("emails/quote_signed_client{$suffix}.html.twig")
            ->textTemplate("emails/quote_signed_client{$suffix}.txt.twig")
            ->context(['quote' => $quote, 'signature' => $signature, 'paymentUrl' => $paymentUrl])
            ->attach($pdfBytes, $isEnglish ? "quote-{$short}-signed.pdf" : "devis-{$short}-signe.pdf", 'application/pdf');

        $this->mailer->send($email);
    }

    public function sendQuoteSignedToAdmin(Quote $quote, QuoteSignature $signature, string $pdfBytes): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->replyTo(new Address($quote->getClientEmail(), $quote->getClientName()))
            ->subject(sprintf('Devis signé — %s — %s', $quote->getPackage()->getName(), $quote->getClientName()))
            ->htmlTemplate('emails/quote_signed_admin.html.twig')
            ->textTemplate('emails/quote_signed_admin.txt.twig')
            ->context(['quote' => $quote, 'signature' => $signature, 'adminUrl' => $this->adminUrl($quote)])
            ->attach($pdfBytes, sprintf('devis-%s-signe.pdf', $this->shortId($quote)), 'application/pdf');

        $this->mailer->send($email);
    }

    public function sendUnexpectedPaymentAlert(
        Quote $quote,
        QuoteStatus $previousStatus,
        ?string $sessionId,
        ?string $customerId,
        ?string $subscriptionId,
    ): void {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->subject(sprintf('⚠ Paiement inattendu — devis %s', $this->shortId($quote)))
            ->htmlTemplate('emails/payment_unexpected_admin.html.twig')
            ->textTemplate('emails/payment_unexpected_admin.txt.twig')
            ->context([
                'quote' => $quote,
                'previousStatus' => $previousStatus->value,
                'sessionId' => $sessionId,
                'customerId' => $customerId,
                'subscriptionId' => $subscriptionId,
                'adminUrl' => $this->adminUrl($quote),
            ]);

        $this->mailer->send($email);
    }

    public function sendInvoiceFailedAlert(Quote $quote, FailedInvoice $invoice): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->subject(sprintf($invoice->firstPayment ? '⚠ Premier paiement refusé — %s' : '⚠ Paiement mensuel refusé — %s', $quote->getClientName()))
            ->htmlTemplate('emails/payment_failed_admin.html.twig')
            ->textTemplate('emails/payment_failed_admin.txt.twig')
            ->context([
                'quote' => $quote,
                'invoice' => $invoice,
                'nextAttempt' => $invoice->nextAttemptAt === null ? null : $this->formatDateTime($invoice->nextAttemptAt, 'fr_CA'),
                'adminUrl' => $this->adminUrl($quote),
            ]);

        $this->mailer->send($email);
    }

    public function sendSubscriptionCancelledAlert(Quote $quote, CancelledSubscription $subscription): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'rivierematthieu.com'))
            ->to($this->adminEmail)
            ->subject(sprintf('⚠ Abonnement annulé — %s', $quote->getClientName()))
            ->htmlTemplate('emails/subscription_cancelled_admin.html.twig')
            ->textTemplate('emails/subscription_cancelled_admin.txt.twig')
            ->context([
                'quote' => $quote,
                'subscription' => $subscription,
                'endedAt' => $subscription->endedAt === null ? null : $this->formatDateTime($subscription->endedAt, 'fr_CA'),
                'reason' => match ($subscription->reason) {
                    'cancellation_requested' => 'demande d’annulation dans Stripe',
                    'payment_failed' => 'paiements refusés',
                    'payment_disputed' => 'paiement contesté par le client',
                    null => 'non précisée',
                    default => $subscription->reason,
                },
                'adminUrl' => $this->adminUrl($quote),
            ]);

        $this->mailer->send($email);
    }

    private function clientEmail(Quote $quote): TemplatedEmail
    {
        return (new TemplatedEmail())
            ->from(new Address($this->fromEmail, 'Matthieu Rivière'))
            ->to(new Address($quote->getClientEmail(), $quote->getClientName()));
    }

    private function adminUrl(Quote $quote): string
    {
        return sprintf('%s/admin/quotes/%s', rtrim($this->publicBaseUrl, '/'), $quote->getId());
    }

    private function shortId(Quote $quote): string
    {
        return substr((string) $quote->getId(), 0, 8);
    }

    private function formatExpiry(Quote $quote): ?string
    {
        $expires = $quote->getPaymentTokenExpiresAt();
        if ($expires === null) {
            return null;
        }

        return $this->formatDateTime($expires, $quote->getLocale() === 'en' ? 'en_CA' : 'fr_CA');
    }

    private function formatDateTime(\DateTimeImmutable $date, string $locale): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::SHORT, 'America/Toronto');

        return (string) $formatter->format($date);
    }
}
