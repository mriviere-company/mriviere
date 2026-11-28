<?php

declare(strict_types=1);

namespace App\Service\Pdf;

use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Service\Legal\Cgv;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

/** Renders the signed quote (quote + proof block + full CGV appendix) as a Letter PDF, in the quote's language. */
final readonly class SignedQuotePdfRenderer
{
    private const TEMPLATE = 'pdf/signed_quote.html.twig';
    private const TIMEZONE = 'America/Toronto';

    private const LABELS = [
        'fr' => [
            'docTitle' => 'Devis signé',
            'brand' => 'Studio de développement web — Matthieu Rivière',
            'selfEmployed' => 'Travailleur autonome — Québec (Canada)',
            'neq' => 'NEQ',
            'reference' => 'Référence du devis',
            'requestDate' => 'Demande reçue le',
            'acceptedDate' => 'Devis validé le',
            'client' => 'Client',
            'company' => 'Entreprise',
            'email' => 'Courriel',
            'phone' => 'Téléphone',
            'address' => 'Adresse',
            'offer' => 'Offre',
            'package' => 'Forfait',
            'pages' => 'pages',
            'creation' => 'Création du site (paiement unique)',
            'monthly' => 'Abonnement mensuel',
            'perMonth' => '/mois',
            'deposit' => 'Acompte 50 % de la création',
            'firstMonth' => 'Premier mois d’abonnement',
            'dueNow' => 'À régler en ligne après la signature (acompte + premier mois)',
            'balance' => 'Solde de la création, à la livraison',
            'commitment' => 'Engagement',
            'commitmentValue' => '12 mois d’abonnement minimum',
            'taxes' => 'TPS/TVQ non applicable — petit fournisseur',
            'adminMessage' => 'Message de Matthieu Rivière',
            'brief' => 'Brief du projet',
            'cgvTitle' => 'Annexe — Conditions générales de vente',
            'version' => 'Version',
            'proofTitle' => 'Signature électronique et preuve',
            'consent' => 'Le signataire a coché « J’ai lu et j’accepte le devis et les conditions générales de vente », saisi son nom complet et tracé sa signature ci-dessous.',
            'signerName' => 'Nom saisi par le signataire',
            'signedOn' => 'Signé électroniquement le %date% à %time%',
            'timezone' => 'Fuseau horaire',
            'ip' => 'Adresse IP',
            'browser' => 'Navigateur',
            'signerEmail' => 'Courriel du devis',
            'cgvAccepted' => 'Version des CGV acceptée',
            'contentHash' => 'Empreinte SHA-256 du contenu signé',
            'contentHashHelp' => 'Calculée sur les données du devis (forfait, montants, acompte, message, client, signataire, langue) et sur le texte intégral des CGV reproduites en annexe.',
            'page' => 'Page',
        ],
        'en' => [
            'docTitle' => 'Signed quote',
            'brand' => 'Web development studio — Matthieu Rivière',
            'selfEmployed' => 'Self-employed — Québec (Canada)',
            'neq' => 'NEQ (Québec enterprise number)',
            'reference' => 'Quote reference',
            'requestDate' => 'Request received on',
            'acceptedDate' => 'Quote approved on',
            'client' => 'Client',
            'company' => 'Company',
            'email' => 'Email',
            'phone' => 'Phone',
            'address' => 'Address',
            'offer' => 'Offer',
            'package' => 'Package',
            'pages' => 'pages',
            'creation' => 'Website creation (one-time payment)',
            'monthly' => 'Monthly subscription',
            'perMonth' => '/month',
            'deposit' => '50% deposit on the creation',
            'firstMonth' => 'First month of subscription',
            'dueNow' => 'Payable online after signing (deposit + first month)',
            'balance' => 'Creation balance, due on delivery',
            'commitment' => 'Commitment',
            'commitmentValue' => '12-month minimum subscription',
            'taxes' => 'GST/QST not applicable — small supplier',
            'adminMessage' => 'Message from Matthieu Rivière',
            'brief' => 'Project brief',
            'cgvTitle' => 'Appendix — Terms and conditions of sale',
            'version' => 'Version',
            'proofTitle' => 'Electronic signature and proof',
            'consent' => 'The signer ticked “I have read and accept the quote and the terms and conditions of sale”, typed their full name and drew their signature below.',
            'signerName' => 'Name typed by the signer',
            'signedOn' => 'Signed electronically on %date% at %time%',
            'timezone' => 'Time zone',
            'ip' => 'IP address',
            'browser' => 'Browser',
            'signerEmail' => 'Quote email',
            'cgvAccepted' => 'Accepted terms version',
            'contentHash' => 'SHA-256 fingerprint of the signed content',
            'contentHashHelp' => 'Computed over the quote data (package, amounts, deposit, message, client, signer, language) and the full text of the terms reproduced in the appendix.',
            'page' => 'Page',
        ],
    ];

    private const DATE_PATTERNS = ['fr' => 'd MMMM y', 'en' => 'MMMM d, y'];
    private const TIME_PATTERNS = ['fr' => "HH 'h' mm", 'en' => 'HH:mm'];

    public function __construct(private Environment $twig)
    {
    }

    public function render(Quote $quote, QuoteSignature $signature, Cgv $cgv): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setDefaultPaperSize('letter');
        $options->setDefaultPaperOrientation('portrait');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($quote, $signature, $cgv), 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        // "Page X / Y" in the footer: the total is only known once rendered (CSS counter(pages) is not supported).
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        if ($font !== null) {
            $label = self::LABELS[$this->locale($quote)]['page'] . ' {PAGE_NUM} / {PAGE_COUNT}';
            $canvas->page_text($canvas->get_width() - 100, $canvas->get_height() - 33, $label, $font, 7.5, [0.357, 0.38, 0.439]);
        }

        return (string) $dompdf->output();
    }

    /** The HTML handed to dompdf — public so its content can be asserted without parsing a PDF. */
    public function html(Quote $quote, QuoteSignature $signature, Cgv $cgv): string
    {
        $locale = $this->locale($quote);
        $signedAt = $signature->getSignedAt()->setTimezone(new \DateTimeZone(self::TIMEZONE));
        $acceptedAt = $quote->getAcceptedAt();

        return $this->twig->render(self::TEMPLATE, [
            'locale' => $locale,
            'l' => self::LABELS[$locale],
            'quote' => $quote,
            'signature' => $signature,
            'cgv' => $cgv,
            'shortRef' => substr($quote->getId()->toRfc4122(), 0, 8),
            'signatureDataUri' => 'data:image/png;base64,' . $signature->getSignatureBase64(),
            'requestDate' => $this->format($quote->getCreatedAt(), self::DATE_PATTERNS[$locale], $locale),
            'acceptedDate' => $acceptedAt === null ? null : $this->format($acceptedAt, self::DATE_PATTERNS[$locale], $locale),
            'signedDate' => $this->format($signedAt, self::DATE_PATTERNS[$locale], $locale),
            'signedTime' => $this->format($signedAt, self::TIME_PATTERNS[$locale], $locale),
            'signedZone' => sprintf('%s (UTC%s)', self::TIMEZONE, $signedAt->format('P')),
        ]);
    }

    /** @return 'fr'|'en' */
    private function locale(Quote $quote): string
    {
        return $quote->getLocale() === 'en' ? 'en' : 'fr';
    }

    private function format(\DateTimeImmutable $date, string $pattern, string $locale): string
    {
        $formatter = new \IntlDateFormatter(
            $locale === 'en' ? 'en_CA' : 'fr_CA',
            \IntlDateFormatter::NONE,
            \IntlDateFormatter::NONE,
            self::TIMEZONE,
            \IntlDateFormatter::GREGORIAN,
            $pattern,
        );

        return (string) $formatter->format($date);
    }
}
