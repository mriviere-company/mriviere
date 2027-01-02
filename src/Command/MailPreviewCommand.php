<?php

declare(strict_types=1);

namespace App\Command;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Config\QuoteStatus;
use App\Entity\CallbackRequest;
use App\Entity\ContactMessage;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Service\MailerService;
use App\Service\Payment\CancelledSubscription;
use App\Service\Payment\FailedInvoice;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends one of the site's emails filled with sample data, to check its design
 * in a real mail client. Nothing is persisted: the quote, signature, contact
 * message and callback request only live in memory. Client emails go to <to>;
 * admin emails go to ADMIN_EMAIL, as in production.
 */
#[AsCommand(
    name: 'app:mail:preview',
    description: 'Envoie un courriel du site avec des données d\'exemple (aperçu du design).',
)]
final class MailPreviewCommand extends Command
{
    private const CLIENT_TYPES = ['receipt', 'accepted', 'phone', 'declined', 'signed-client'];
    private const ADMIN_TYPES = ['admin-quote', 'signed-admin', 'payment-alert', 'payment-failed', 'first-payment-failed', 'subscription-cancelled', 'contact', 'callback'];

    public function __construct(
        private readonly MailerService $mailer,
        private readonly string $publicBaseUrl,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('type', InputArgument::REQUIRED, 'Type : ' . implode(', ', [...self::CLIENT_TYPES, ...self::ADMIN_TYPES]))
            ->addArgument('to', InputArgument::REQUIRED, 'Destinataire des courriels client (les courriels admin partent vers ADMIN_EMAIL)')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Langue des courriels client : fr ou en', 'fr');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $type = (string) $input->getArgument('type');
        $to = trim((string) $input->getArgument('to'));
        $locale = (string) $input->getOption('locale');

        if (!in_array($type, [...self::CLIENT_TYPES, ...self::ADMIN_TYPES], true)) {
            $io->error(sprintf('Type inconnu « %s ». Types : %s.', $type, implode(', ', [...self::CLIENT_TYPES, ...self::ADMIN_TYPES])));
            return Command::FAILURE;
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $io->error('Adresse courriel invalide.');
            return Command::FAILURE;
        }
        if (!in_array($locale, ['fr', 'en'], true)) {
            $io->error('Langue invalide : fr ou en.');
            return Command::FAILURE;
        }

        $now = new \DateTimeImmutable();
        $quote = $this->sampleQuote($to, $locale);
        $paymentUrl = rtrim($this->publicBaseUrl, '/') . '/devis/paiement/exemple?t=apercu&locale=' . $locale;
        $pdf = "%PDF-1.4\n% Apercu - document factice\n";
        // Placeholder link: a preview never creates an unsubscribe row.
        $unsubscribeUrl = rtrim($this->publicBaseUrl, '/') . '/desabonnement/apercu/0?locale=' . $locale;

        if ($type === 'phone') {
            $quote->setOrigin(QuoteOrigin::Phone);
        }
        if (in_array($type, ['accepted', 'phone', 'declined', 'signed-client', 'signed-admin', 'payment-alert', 'payment-failed', 'first-payment-failed', 'subscription-cancelled'], true)) {
            $message = $locale === 'en' ? 'Sample message: delivery within two weeks.' : 'Message d\'exemple : livraison sous deux semaines.';
            $quote->accept($quote->getPackage(), 209900, 7900, $message, hash('sha256', 'apercu'), $now->modify('+30 days'), $now);
        }
        $signature = new QuoteSignature($quote, 'Client Exemple', base64_encode('apercu'), $to, '203.0.113.7', 'Aperçu', 'apercu', $locale, str_repeat('0', 64), $now);

        match ($type) {
            'receipt' => $this->mailer->sendQuoteClientReceipt($quote),
            'accepted', 'phone' => $this->mailer->sendQuoteAccepted($quote, $paymentUrl, $unsubscribeUrl),
            'declined' => $this->declined($quote, $now),
            'signed-client' => $this->mailer->sendQuoteSignedToClient($quote, $signature, $pdf, $paymentUrl),
            'admin-quote' => $this->mailer->sendQuoteAdminNotification($quote),
            'signed-admin' => $this->mailer->sendQuoteSignedToAdmin($quote, $signature, $pdf),
            'payment-alert' => $this->mailer->sendUnexpectedPaymentAlert($quote, QuoteStatus::Declined, 'cs_exemple', 'cus_exemple', 'sub_exemple'),
            'payment-failed' => $this->mailer->sendInvoiceFailedAlert($quote, new FailedInvoice('sub_exemple', 7900, 1, $now->modify('+3 days'), 'https://invoice.stripe.com/exemple')),
            'first-payment-failed' => $this->mailer->sendInvoiceFailedAlert($quote, new FailedInvoice('sub_exemple', 112850, 1, null, 'https://invoice.stripe.com/exemple', true)),
            'subscription-cancelled' => $this->mailer->sendSubscriptionCancelledAlert($quote, new CancelledSubscription('sub_exemple', $now, 'cancellation_requested')),
            'contact' => $this->mailer->sendContactNotification(new ContactMessage('Client Exemple', $to, 'Bonjour, ceci est un message d\'exemple envoyé depuis le formulaire de contact.')),
            'callback' => $this->mailer->sendCallbackNotification(new CallbackRequest('Client Exemple', $to, '514 555 0100', $now->modify('+1 day'))),
        };

        $recipient = in_array($type, self::CLIENT_TYPES, true) ? $to : 'ADMIN_EMAIL';
        $io->success(sprintf('Aperçu « %s » (%s) envoyé à %s.', $type, $locale, $recipient));

        return Command::SUCCESS;
    }

    private function sampleQuote(string $email, string $locale): Quote
    {
        $package = (new Package(PackageSlug::Standard, 'Standard'))
            ->setOneShotPriceCents(209900)
            ->setMonthlyPriceCents(7900)
            ->setMaxPages(5);
        $quote = new Quote($package, 'Client Exemple', $email, '514 555 0100', 'Projet d\'exemple : site vitrine de 5 pages avec formulaire de contact et galerie photos.');
        $quote->setClientCompany('Entreprise Exemple');
        $quote->setLocale($locale);

        return $quote;
    }

    private function declined(Quote $quote, \DateTimeImmutable $now): void
    {
        $quote->decline($quote->getLocale() === 'en' ? 'Sample reason: the project is outside my current scope.' : 'Raison d\'exemple : le projet sort de mon périmètre actuel.', $now);
        $this->mailer->sendQuoteDeclined($quote);
    }
}
