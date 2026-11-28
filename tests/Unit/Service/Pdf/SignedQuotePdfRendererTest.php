<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Pdf;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Service\Legal\CgvProvider;
use App\Service\Pdf\SignedQuotePdfRenderer;
use App\Tests\Double\SignaturePng;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class SignedQuotePdfRendererTest extends KernelTestCase
{
    private SignedQuotePdfRenderer $renderer;
    private CgvProvider $cgv;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $twig = $container->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $this->renderer = new SignedQuotePdfRenderer($twig);
        $this->cgv = new CgvProvider((string) $container->getParameter('kernel.project_dir'));
    }

    private function quote(string $locale, string $clientName): Quote
    {
        $package = (new Package(PackageSlug::Standard, 'STANDARD'))
            ->setOneShotPriceCents(59900)->setMonthlyPriceCents(4900)->setMaxPages(5);
        $quote = (new Quote($package, $clientName, 'elodie@example.com', '+1 514 555 0199', "Site pour ma boulangerie.\nDeux langues."))
            ->setClientCompany('Boulangerie Bérubé')
            ->setClientAddress('12 rue Saint-Denis, Montréal (Québec)')
            ->setLocale($locale);
        $quote->accept($package, 59900, 4900, 'Délai : 10 jours ouvrés.', str_repeat('b', 64), new \DateTimeImmutable('2026-12-28 15:00:00 UTC'), new \DateTimeImmutable('2026-11-28 14:00:00 UTC'));

        return $quote;
    }

    private function signature(Quote $quote, string $userAgent): QuoteSignature
    {
        return new QuoteSignature(
            $quote,
            $quote->getClientName(),
            SignaturePng::base64(),
            $quote->getClientEmail(),
            '203.0.113.7',
            $userAgent,
            '2026-11-28',
            $quote->getLocale(),
            str_repeat('a', 64),
            new \DateTimeImmutable('2026-11-28 15:15:00 UTC'),
        );
    }

    public function testRendersPdfWithAccentsAndLongUserAgent(): void
    {
        $quote = $this->quote('fr', 'Élodie Bérubé-Gagnon');
        $signature = $this->signature($quote, str_repeat('Mozilla/5.0(X11;Linux)', 28) . 'abcd');
        $cgv = $this->cgv->forLocale('fr');

        $bytes = $this->renderer->render($quote, $signature, $cgv);

        self::assertTrue(str_starts_with($bytes, '%PDF'));

        $html = $this->renderer->html($quote, $signature, $cgv);
        self::assertStringContainsString('<html lang="fr">', $html);
        self::assertStringContainsString('Élodie Bérubé-Gagnon', $html);
        self::assertStringContainsString('599 $ CAD', $html);
        self::assertStringContainsString('49 $ CAD', $html);
        self::assertStringContainsString('299,50 $ CAD', $html);           // deposit, cents kept
        self::assertStringContainsString('348,50 $ CAD', $html);           // deposit + first month
        self::assertStringContainsString('TPS/TVQ non applicable — petit fournisseur', $html);
        self::assertStringContainsString('2279489522', $html);
        self::assertStringContainsString('3915 Croissant Olivier, Brossard (Québec) J4Y 2L2', $html);
        self::assertStringContainsString('Délai : 10 jours ouvrés.', $html);
        self::assertStringContainsString('Site pour ma boulangerie.<br />', $html);
        self::assertStringContainsString($cgv->sections[0]['title'], $html);
        self::assertStringContainsString($cgv->sections[8]['title'], $html);
        self::assertStringContainsString('src="data:image/png;base64,' . $signature->getSignatureBase64() . '"', $html);
        self::assertStringContainsString('28 novembre 2026', $html);
        self::assertStringContainsString('10 h 15', $html);             // 15:15 UTC shown in America/Toronto
        self::assertStringContainsString('America/Toronto', $html);
        self::assertStringContainsString('203.0.113.7', $html);
        self::assertStringContainsString(str_repeat('a', 64), $html);
        self::assertStringContainsString($signature->getUserAgent(), $html);
    }

    public function testRendersEnglish(): void
    {
        $quote = $this->quote('en', 'Elodie Berube');
        $signature = $this->signature($quote, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)');
        $cgv = $this->cgv->forLocale('en');

        $bytes = $this->renderer->render($quote, $signature, $cgv);

        self::assertTrue(str_starts_with($bytes, '%PDF'));

        $html = $this->renderer->html($quote, $signature, $cgv);
        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('$299.50 CAD', $html);
        self::assertStringContainsString('$599 CAD', $html);
        self::assertStringContainsString('GST/QST not applicable — small supplier', $html);
        self::assertStringContainsString('Signed electronically', $html);
        self::assertStringContainsString('November 28, 2026', $html);
        self::assertStringContainsString('10:15', $html);
        self::assertStringContainsString($cgv->sections[0]['title'], $html);
        self::assertStringNotContainsString('Signé électroniquement', $html);
    }
}
