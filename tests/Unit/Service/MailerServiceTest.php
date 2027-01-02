<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Config\QuoteStatus;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Service\MailerService;
use App\Service\Payment\CancelledSubscription;
use App\Service\Payment\FailedInvoice;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bridge\Twig\Mime\WrappedTemplatedEmail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Twig\Environment;
use Twig\Extra\CssInliner\CssInlinerExtension;
use Twig\Extra\Inky\InkyExtension;
use Twig\Loader\FilesystemLoader;

final class MailerServiceTest extends TestCase
{
    /** @var list<TemplatedEmail> */
    private array $sent = [];
    private MailerService $service;

    protected function setUp(): void
    {
        $this->sent = [];
        $spy = new class($this->sent) implements MailerInterface {
            /** @param list<TemplatedEmail> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                \assert($message instanceof TemplatedEmail);
                $this->sent[] = $message;
            }
        };
        $this->service = new MailerService($spy, 'noreply@ex.test', 'admin@ex.test', 'https://ex.test');
    }

    private function quote(string $locale = 'fr'): Quote
    {
        $package = (new Package(PackageSlug::Standard, 'Standard'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);
        $quote = new Quote($package, 'Foo Bar', 'foo@example.com', '0612345678', 'Brief de projet.');
        $quote->setLocale($locale);
        $quote->accept($package, 59900, 4900, 'Merci !', hash('sha256', 'x'), new \DateTimeImmutable('2026-12-28 10:00:00'), new \DateTimeImmutable('2026-11-28 10:00:00'));

        return $quote;
    }

    private function signature(Quote $quote): QuoteSignature
    {
        return new QuoteSignature($quote, 'Foo Bar', 'data', 'foo@example.com', '127.0.0.1', 'UA', 'v1', $quote->getLocale(), str_repeat('a', 64), new \DateTimeImmutable('2026-11-29 15:00:00'));
    }

    /** Twig configured like the app for emails: templates, @images/@styles namespaces, money + Inky + CSS inliner. */
    private function twig(): Environment
    {
        $root = dirname(__DIR__, 3);
        $loader = new FilesystemLoader($root . '/templates');
        $loader->addPath($root . '/public/img', 'images');
        $loader->addPath($root . '/templates/emails/styles', 'styles');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new \App\Twig\MoneyExtension());
        $twig->addExtension(new \App\Twig\QuebecDateExtension());
        $twig->addExtension(new InkyExtension());
        $twig->addExtension(new CssInlinerExtension());

        return $twig;
    }

    /** @param array<string, mixed> $ctx */
    private function renderHtml(string $template, array $ctx): string
    {
        $twig = $this->twig();
        $ctx['email'] = new WrappedTemplatedEmail($twig, new TemplatedEmail());

        return $twig->render('emails/' . $template, $ctx);
    }

    public function testReceiptUsesTheBrandLayout(): void
    {
        $html = $this->renderHtml('quote_client.html.twig', ['quote' => $this->quote()]);

        self::assertStringContainsString('#0F2A5F', $html);
        self::assertStringContainsString('cid:', $html);
        self::assertStringContainsString('Merci pour votre demande de devis', $html);
        self::assertMatchesRegularExpression('/599(\s|&nbsp;)\$(\s|&nbsp;)CAD/u', $html);
        self::assertStringContainsString('Création', $html);
    }

    public function testReceiptEmbedsTheLogo(): void
    {
        $this->service->sendQuoteClientReceipt($this->quote());
        $email = $this->sent[0];
        (new BodyRenderer($this->twig()))->render($email);

        $inline = array_values(array_filter(
            $email->getAttachments(),
            static fn ($part) => $part->getPreparedHeaders()->getHeaderBody('Content-Disposition') === 'inline'
                || str_contains((string) $part->getPreparedHeaders()->get('Content-Disposition')?->getBodyAsString(), 'inline'),
        ));
        self::assertCount(1, $inline, 'the logo must travel inside the email');
        self::assertSame('image/png', $inline[0]->getMediaType() . '/' . $inline[0]->getMediaSubtype());
        self::assertStringContainsString('cid:' . $inline[0]->getContentId(), (string) $email->getHtmlBody());
    }

    public function testReceiptHtmlStaysUnderGmailClipLimit(): void
    {
        $html = $this->renderHtml('quote_client.html.twig', ['quote' => $this->quote()]);

        self::assertLessThan(90000, strlen($html), 'Gmail clips HTML bodies above 102 KB');
    }

    public function testEveryHtmlEmailUsesTheLayoutAndStaysSmall(): void
    {
        $quote = $this->quote();
        $ctx = [
            'quote' => $quote, 'signature' => $this->signature($quote), 'paymentUrl' => 'https://ex.test/devis/paiement/abc?t=T&locale=fr',
            'adminUrl' => 'https://ex.test/admin/quotes/x', 'expiresAt' => '28 décembre 2026', 'previousStatus' => 'declined',
            'sessionId' => 'cs_1', 'customerId' => null, 'subscriptionId' => 'sub_1',
            'invoice' => new FailedInvoice('sub_1', 7900, 1, null, 'https://invoice.stripe.com/i/x'), 'nextAttempt' => '3 février 2027 à 10 h 30',
            'subscription' => new CancelledSubscription('sub_1', null, 'payment_failed'), 'endedAt' => null, 'reason' => 'paiements refusés',
            'message' => new \App\Entity\ContactMessage('Jean Test', 'jean@example.ca', "Bonjour,\nun message."),
            'callback' => new \App\Entity\CallbackRequest('Jean Test', 'jean@example.ca', '514 555 0100', new \DateTimeImmutable('2026-12-01 10:00')),
            'address' => 'marie@exemple.ca', 'unsubscribedAt' => new \DateTimeImmutable('2026-12-01 10:00'),
        ];
        $files = glob(dirname(__DIR__, 3) . '/templates/emails/*.html.twig');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $name = basename($file);
            if ($name === '_layout.html.twig') {
                continue;
            }
            $html = $this->renderHtml($name, $ctx);
            self::assertStringContainsString('#0F2A5F', $html, "$name must use the brand layout");
            self::assertStringContainsString('cid:', $html, "$name must embed the logo");
            self::assertLessThan(90000, strlen($html), "$name exceeds the Gmail clip budget");
        }
    }

    public function testAcceptedEmailKeepsThePaymentLinkIntact(): void
    {
        $url = 'https://ex.test/devis/paiement/abc?t=TOKEN_123&locale=fr';

        $html = $this->renderHtml('quote_accepted.html.twig', ['quote' => $this->quote(), 'paymentUrl' => $url, 'expiresAt' => '28 décembre 2026']);

        self::assertStringContainsString('href="' . htmlspecialchars($url, ENT_QUOTES) . '"', $html);
    }

    public function testClientEmailsWithAmountsCarryTheTaxNote(): void
    {
        $quote = $this->quote();
        $ctx = ['quote' => $quote, 'signature' => $this->signature($quote), 'paymentUrl' => 'https://ex.test/p', 'expiresAt' => null];
        foreach (['quote_client', 'quote_accepted', 'quote_signed_client'] as $name) {
            self::assertStringContainsString('TPS/TVQ non applicable — petit fournisseur', $this->renderHtml("$name.html.twig", $ctx), $name);
            self::assertStringContainsString('GST/QST not applicable — small supplier', $this->renderHtml("{$name}_en.html.twig", $ctx), "{$name}_en");
        }
        self::assertStringNotContainsString('TPS/TVQ', $this->renderHtml('quote_declined.html.twig', $ctx), 'no amounts, no tax note');
    }

    public function testHeaderLogoIsOpaqueAndHasALightAltText(): void
    {
        $html = $this->renderHtml('quote_client.html.twig', ['quote' => $this->quote()]);

        self::assertMatchesRegularExpression('/<img[^>]*class="logo"[^>]*style="[^"]*color: ?#FFFFFF/i', $html, 'alt text must stay readable on navy');
        $png = imagecreatefrompng(dirname(__DIR__, 3) . '/public/img/mriviere-wordmark-email-180.png');
        self::assertNotFalse($png);
        foreach ([[0, 0], [imagesx($png) - 1, imagesy($png) - 1]] as [$x, $y]) {
            $c = imagecolorsforindex($png, imagecolorat($png, $x, $y));
            self::assertSame([0x0F, 0x2A, 0x5F, 0], [$c['red'], $c['green'], $c['blue'], $c['alpha']], 'logo background must be opaque navy');
        }
    }

    public function testLayoutKeepsTheHtml5Doctype(): void
    {
        $html = $this->renderHtml('quote_client.html.twig', ['quote' => $this->quote()]);

        self::assertMatchesRegularExpression('/^\s*<!DOCTYPE html>/i', $html);
        self::assertStringNotContainsString('HTML 4.0', $html);
    }

    public function testAcceptedEmailIsLocalized(): void
    {
        $this->service->sendQuoteAccepted($this->quote('en'), 'https://ex.test/devis/abc', 'https://ex.test/desabonnement/i/s?locale=en');

        self::assertCount(1, $this->sent);
        $email = $this->sent[0];
        self::assertSame('Your quote is approved — rivierematthieu.com', $email->getSubject());
        self::assertSame('emails/quote_accepted_en.html.twig', $email->getHtmlTemplate());
        self::assertSame('emails/quote_accepted_en.txt.twig', $email->getTextTemplate());
        self::assertSame('https://ex.test/devis/abc', $email->getContext()['paymentUrl']);
    }

    public function testDeclinedEmailIsFrenchByDefault(): void
    {
        $this->service->sendQuoteDeclined($this->quote());

        self::assertSame('Votre demande de devis — rivierematthieu.com', $this->sent[0]->getSubject());
        self::assertSame('emails/quote_declined.html.twig', $this->sent[0]->getHtmlTemplate());
    }

    public function testSignedClientEmailAttachesPdf(): void
    {
        $quote = $this->quote();
        $this->service->sendQuoteSignedToClient($quote, $this->signature($quote), '%PDF-bytes', 'https://ex.test/devis/abc');

        $email = $this->sent[0];
        self::assertCount(1, $email->getAttachments());
        $part = $email->getAttachments()[0];
        self::assertSame('devis-' . substr((string) $quote->getId(), 0, 8) . '-signe.pdf', $part->getPreparedHeaders()->getHeaderParameter('Content-Disposition', 'filename'));
        self::assertSame('application/pdf', $part->getMediaType() . '/' . $part->getMediaSubtype());
    }

    public function testSignedClientEmailAttachmentNameInEnglish(): void
    {
        $quote = $this->quote('en');
        $this->service->sendQuoteSignedToClient($quote, $this->signature($quote), '%PDF-bytes', 'https://ex.test/devis/abc');

        $part = $this->sent[0]->getAttachments()[0];
        self::assertSame('quote-' . substr((string) $quote->getId(), 0, 8) . '-signed.pdf', $part->getPreparedHeaders()->getHeaderParameter('Content-Disposition', 'filename'));
    }

    public function testAdminEmailsCarryAdminUrl(): void
    {
        $quote = $this->quote();
        $expected = 'https://ex.test/admin/quotes/' . $quote->getId();

        $this->service->sendQuoteAdminNotification($quote);
        $this->service->sendQuoteSignedToAdmin($quote, $this->signature($quote), '%PDF-bytes');

        self::assertSame($expected, $this->sent[0]->getContext()['adminUrl']);
        self::assertSame($expected, $this->sent[1]->getContext()['adminUrl']);
        self::assertCount(1, $this->sent[1]->getAttachments());
        self::assertSame('Devis signé — Standard — Foo Bar', $this->sent[1]->getSubject());
    }

    public function testUnexpectedPaymentAlertGoesToAdmin(): void
    {
        $quote = $this->quote();
        $this->service->sendUnexpectedPaymentAlert($quote, QuoteStatus::Declined, 'cs_1', 'cus_1', 'sub_1');

        $email = $this->sent[0];
        self::assertSame('admin@ex.test', $email->getTo()[0]->getAddress());
        self::assertSame('⚠ Paiement inattendu — devis ' . substr((string) $quote->getId(), 0, 8), $email->getSubject());
        self::assertSame('cs_1', $email->getContext()['sessionId']);
        self::assertSame('https://ex.test/admin/quotes/' . $quote->getId(), $email->getContext()['adminUrl']);
    }

    public function testFailedMonthlyPaymentAlertGoesToAdmin(): void
    {
        $quote = $this->quote();
        $this->service->sendInvoiceFailedAlert($quote, new FailedInvoice('sub_1', 7900, 2, new \DateTimeImmutable('2027-02-03 15:30', new \DateTimeZone('UTC')), 'https://invoice.stripe.com/i/x'));

        $email = $this->sent[0];
        self::assertSame('admin@ex.test', $email->getTo()[0]->getAddress());
        self::assertSame('⚠ Paiement mensuel refusé — ' . $quote->getClientName(), $email->getSubject());
        $text = $this->twig()->render((string) $email->getTextTemplate(), $email->getContext());
        self::assertStringContainsString('79 $ CAD', $text);
        self::assertStringContainsString('Tentative : 2', $text);
        // Québec time, in French.
        self::assertMatchesRegularExpression('/3 février 2027.*10.*30/u', $text);
        self::assertStringContainsString($quote->getClientEmail(), $text);
        self::assertStringContainsString('https://invoice.stripe.com/i/x', $text);
        self::assertStringContainsString('https://ex.test/admin/quotes/' . $quote->getId(), $text);
    }

    public function testFailedMonthlyPaymentAlertSaysWhenStripeStopsTrying(): void
    {
        $this->service->sendInvoiceFailedAlert($this->quote(), new FailedInvoice('sub_1', 7900, 4, null, null));

        $email = $this->sent[0];
        $text = $this->twig()->render((string) $email->getTextTemplate(), $email->getContext());
        self::assertStringContainsString('aucune, Stripe n’essaiera plus', $text);
        self::assertStringNotContainsString('Facture Stripe', $text);
    }

    public function testRefusedFirstPaymentAlertSaysTheClientCanTryAgain(): void
    {
        $quote = $this->quote();
        $this->service->sendInvoiceFailedAlert($quote, new FailedInvoice('sub_1', 112850, 1, null, 'https://invoice.stripe.com/i/x', true));

        [$email, $html, $text] = $this->sentAndRendered();
        self::assertSame('admin@ex.test', $email->getTo()[0]->getAddress());
        self::assertSame('⚠ Premier paiement refusé — ' . $quote->getClientName(), $email->getSubject());
        foreach ([html_entity_decode($html), $text] as $body) {
            self::assertStringContainsString('1 128,50 $ CAD', str_replace(["\u{00a0}", "\u{202f}"], ' ', $body));
            self::assertStringContainsString('acompte et premier mois', $body);
            self::assertStringContainsString('peut réessayer avec une autre carte', $body);
            self::assertStringContainsString('https://invoice.stripe.com/i/x', $body);
            self::assertStringContainsString('https://ex.test/admin/quotes/' . $quote->getId(), $body);
            self::assertStringNotContainsString('mensuel', $body);
            self::assertStringNotContainsString('n’essaiera plus', $body);
        }
    }

    public function testCancelledSubscriptionAlertGoesToAdmin(): void
    {
        $quote = $this->quote();
        $this->service->sendSubscriptionCancelledAlert($quote, new CancelledSubscription('sub_1', new \DateTimeImmutable('2027-02-03 15:30', new \DateTimeZone('UTC')), 'payment_failed'));

        [$email, $html, $text] = $this->sentAndRendered();
        self::assertSame('admin@ex.test', $email->getTo()[0]->getAddress());
        self::assertSame('⚠ Abonnement annulé — ' . $quote->getClientName(), $email->getSubject());
        foreach ([html_entity_decode($html), $text] as $body) {
            self::assertStringContainsString('49 $ CAD', $body);
            self::assertStringContainsString('paiements refusés', $body);
            // A client who paid twice may have another one running.
            self::assertStringContainsString('ne prélèvera plus rien pour cet abonnement', $body);
            // Québec time, in French.
            self::assertMatchesRegularExpression('/3 février 2027.*10.*30/u', $body);
            self::assertStringContainsString($quote->getClientEmail(), $body);
            self::assertStringContainsString('sub_1', $body);
            self::assertStringContainsString('https://ex.test/admin/quotes/' . $quote->getId(), $body);
        }
    }

    #[TestWith(['cancellation_requested', 'demande d’annulation'])]
    #[TestWith(['payment_disputed', 'paiement contesté par le client'])]
    #[TestWith(['something_new', 'something_new'])]
    #[TestWith([null, 'non précisée'])]
    public function testCancelledSubscriptionAlertExplainsTheReason(?string $reason, string $expected): void
    {
        $this->service->sendSubscriptionCancelledAlert($this->quote(), new CancelledSubscription('sub_1', null, $reason));

        self::assertStringContainsString($expected, $this->sentAndRendered()[2]);
    }

    public function testAllTemplatesRender(): void
    {
        $twig = $this->twig();
        $quote = $this->quote();
        $ctx = [
            'quote' => $quote, 'signature' => $this->signature($quote), 'paymentUrl' => 'https://ex.test/devis/abc',
            'adminUrl' => 'https://ex.test/admin/quotes/x', 'expiresAt' => '28 décembre 2026', 'previousStatus' => 'declined',
            'sessionId' => 'cs_1', 'customerId' => null, 'subscriptionId' => 'sub_1',
            'invoice' => new FailedInvoice('sub_1', 7900, 1, null, 'https://invoice.stripe.com/i/x'), 'nextAttempt' => '3 février 2027 à 10 h 30',
            'subscription' => new CancelledSubscription('sub_1', null, 'payment_failed'), 'endedAt' => null, 'reason' => 'paiements refusés',
        ];
        $ctx['email'] = new WrappedTemplatedEmail($twig, new TemplatedEmail());
        foreach (glob(dirname(__DIR__, 3) . '/templates/emails/{quote,payment,subscription}_*.twig', GLOB_BRACE) as $file) {
            $out = $twig->render('emails/' . basename($file), $ctx);
            self::assertNotSame('', trim($out), basename($file));
        }
        self::assertStringContainsString('299,50 $ CAD', $twig->render('emails/quote_accepted.txt.twig', $ctx));
        self::assertStringContainsString('$299.50 CAD', $twig->render('emails/quote_accepted_en.txt.twig', $ctx));
        foreach (['html', 'txt'] as $ext) {
            $admin = $twig->render("emails/quote_admin.$ext.twig", $ctx);
            self::assertStringContainsString('299,50 $ CAD', $admin);
            self::assertStringNotContainsString('300 $', $admin);
            self::assertStringNotContainsString('29 950', $admin);
        }
    }

    /** @return array{TemplatedEmail, string, string} the sent email with its rendered HTML and text bodies */
    private function sentAndRendered(): array
    {
        $email = $this->sent[array_key_last($this->sent)];
        (new BodyRenderer($this->twig()))->render($email);

        return [$email, (string) $email->getHtmlBody(), (string) $email->getTextBody()];
    }

    public function testPhoneQuoteUsesTheCallTemplateAndUnsubscribeLink(): void
    {
        $unsubscribe = 'https://ex.test/desabonnement/ID/SIG?locale=fr';
        foreach (['fr' => ['Votre devis — rivierematthieu.com', 'Suite à notre conversation téléphonique', 'Ne plus recevoir de courriels'],
                  'en' => ['Your quote — rivierematthieu.com', 'Following our phone call', 'Stop receiving these emails']] as $locale => [$subject, $intro, $label]) {
            $quote = $this->quote($locale)->setOrigin(QuoteOrigin::Phone);
            $this->service->sendQuoteAccepted($quote, 'https://ex.test/devis/paiement/abc?t=T', $unsubscribe);
            [$email, $html, $text] = $this->sentAndRendered();

            self::assertSame($subject, $email->getSubject());
            self::assertStringContainsString($intro, $html);
            self::assertStringContainsString($intro, $text);
            self::assertStringContainsString(htmlspecialchars($unsubscribe, ENT_QUOTES), $html);
            self::assertStringContainsString($label, $html);
            self::assertStringContainsString($unsubscribe, $text);
            self::assertStringNotContainsString('étudié votre demande', $html);
        }
    }

    public function testWebAcceptedQuoteAlsoCarriesTheUnsubscribeLink(): void
    {
        $unsubscribe = 'https://ex.test/desabonnement/ID/SIG?locale=fr';
        $this->service->sendQuoteAccepted($this->quote(), 'https://ex.test/devis/paiement/abc?t=T', $unsubscribe);
        [$email, $html, $text] = $this->sentAndRendered();

        self::assertSame('Votre devis est validé — rivierematthieu.com', $email->getSubject());
        self::assertStringContainsString(htmlspecialchars($unsubscribe, ENT_QUOTES), $html);
        self::assertStringContainsString('Ne plus recevoir de courriels', $html);
        self::assertStringContainsString($unsubscribe, $text);
    }

    public function testUnsubscribeNotificationGoesToAdmin(): void
    {
        $this->service->sendUnsubscribeNotification('marie@exemple.ca', new \DateTimeImmutable('2026-12-01 10:30'));
        [$email, $html, $text] = $this->sentAndRendered();

        self::assertSame('admin@ex.test', $email->getTo()[0]->getAddress());
        self::assertSame('Désabonnement — marie@exemple.ca', $email->getSubject());
        self::assertStringContainsString('Ne plus appeler', $text);
        self::assertStringContainsString('Ne plus appeler', $html);
    }

    /** Dates are stored in UTC: every admin email shows them in French, at Québec time. */
    public function testAdminEmailsShowFrenchDatesAtQuebecTime(): void
    {
        $utc = new \DateTimeZone('UTC');
        $received = new \DateTimeImmutable('2027-01-02 00:01', $utc);
        $callback = new \App\Entity\CallbackRequest('Jean Test', '', '514 555 0100', new \DateTimeImmutable('2027-01-05 15:30', $utc));
        $message = new \App\Entity\ContactMessage('Jean Test', 'jean@example.ca', 'Bonjour.');
        foreach ([$callback, $message] as $entity) {
            new \ReflectionProperty($entity, 'createdAt')->setValue($entity, $received);
        }
        $quote = $this->quote();
        $receivedText = '1 janvier 2027 à 19 h 01 (heure du Québec)';

        $expectations = [
            [fn () => $this->service->sendCallbackNotification($callback), ["Reçue le $receivedText", 'mardi 5 janvier 2027 à 10 h 30 (heure du Québec)']],
            [fn () => $this->service->sendContactNotification($message), ["Reçu le $receivedText"]],
            [fn () => $this->service->sendUnsubscribeNotification('marie@exemple.ca', $received), ["le $receivedText"]],
            [fn () => $this->service->sendQuoteSignedToAdmin($quote, $this->signature($quote), '%PDF-1.4'), ['le 29 novembre 2026 à 10 h 00 (heure du Québec)']],
        ];
        foreach ($expectations as [$send, $expected]) {
            $send();
            [$email, $html, $text] = $this->sentAndRendered();
            foreach ([html_entity_decode(strip_tags($html)), $text] as $body) {
                foreach ($expected as $date) {
                    self::assertStringContainsString($date, (string) preg_replace('/\s+/u', ' ', $body), (string) $email->getSubject());
                }
            }
        }
    }

    /** Twig swallows the line break that follows a tag: the two lines were glued together. */
    public function testCallbackTextEmailKeepsTheDateOnItsOwnLine(): void
    {
        $this->service->sendCallbackNotification(new \App\Entity\CallbackRequest('Jean Test', 'jean@example.ca', '514 555 0100', new \DateTimeImmutable('+1 day')));

        self::assertMatchesRegularExpression('/^Reçue le /m', $this->sentAndRendered()[2]);
    }
}
