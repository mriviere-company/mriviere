<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Quote;

use App\Config\PackageSlug;
use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Exception\InvalidPaymentLink;
use App\Exception\InvalidQuoteTransition;
use App\Exception\PaymentLinkExpired;
use App\Repository\PackageRepository;
use App\Repository\QuoteSignatureRepository;
use App\Service\Legal\CgvProvider;
use App\Service\MailerService;
use App\Service\Pdf\SignedQuoteArchive;
use App\Service\Pdf\SignedQuotePdfRenderer;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\QuoteSignatureService;
use App\Tests\Double\SignaturePng;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Twig\Environment;

/** Real Doctrine (DAMA rolls back), real Twig + dompdf, archive in a throw-away temp directory. */
final class QuoteSignatureServiceTest extends KernelTestCase
{
    private const RAW_TOKEN = 'raw-token-for-tests';
    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Safari/605.1.15';

    private EntityManagerInterface $em;
    private string $dir;
    private SignedQuoteArchive $archive;
    private CgvProvider $cgv;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->dir = sys_get_temp_dir() . '/signed-quotes-' . bin2hex(random_bytes(6));
        $this->archive = new SignedQuoteArchive($this->dir);
        $this->cgv = new CgvProvider((string) self::getContainer()->getParameter('kernel.project_dir'));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function service(?MailerService $mailer = null, ?LoggerInterface $logger = null): QuoteSignatureService
    {
        $container = self::getContainer();
        $twig = $container->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new QuoteSignatureService(
            $container->get(PaymentLinkTokens::class),
            $this->cgv,
            new SignedQuotePdfRenderer($twig),
            $this->archive,
            $mailer ?? $container->get(MailerService::class),
            $this->em,
            $logger ?? new NullLogger(),
        );
    }

    private function acceptedQuote(string $expiresIn = '+30 days'): Quote
    {
        $package = self::getContainer()->get(PackageRepository::class)->findOneBySlug(PackageSlug::Standard);
        self::assertNotNull($package, 'The Standard package must exist (fixtures).');
        $quote = new Quote($package, 'Élodie Bérubé-Gagnon', 'elodie@example.com', '+1 514 555 0199', 'Site vitrine pour une boulangerie.');
        $now = new \DateTimeImmutable();
        $quote->accept($package, 59900, 4900, 'Bienvenue !', hash('sha256', self::RAW_TOKEN), $now->modify($expiresIn), $now->modify('-1 hour'));
        $this->em->persist($quote);
        $this->em->flush();

        return $quote;
    }

    private function sign(QuoteSignatureService $service, Quote $quote, string $token = self::RAW_TOKEN, string $name = '  Élodie Bérubé-Gagnon  ', bool $accepted = true): QuoteSignature
    {
        return $service->sign($quote, $token, $name, $accepted, SignaturePng::dataUrl(), '203.0.113.7', self::UA);
    }

    private function signatureCount(Quote $quote): int
    {
        return count(self::getContainer()->get(QuoteSignatureRepository::class)->findAllFor($quote));
    }

    public function testSignStoresProofPdfAndStatus(): void
    {
        $quote = $this->acceptedQuote();

        $signature = $this->sign($this->service(), $quote);

        self::assertSame(QuoteStatus::Signed, $quote->getStatus());
        self::assertNotNull($signature->getId());
        self::assertSame('Élodie Bérubé-Gagnon', $signature->getSignerName());
        self::assertSame('elodie@example.com', $signature->getSignerEmail());
        self::assertSame('203.0.113.7', $signature->getIp());
        self::assertSame(self::UA, $signature->getUserAgent());
        self::assertSame('fr', $signature->getLocale());
        $cgv = $this->cgv->forLocale('fr');
        self::assertSame($cgv->version, $signature->getCgvVersion());

        $path = $signature->getPdfPath();
        self::assertNotNull($path);
        self::assertTrue($this->archive->exists($path));
        $bytes = $this->archive->read($path);
        self::assertTrue(str_starts_with($bytes, '%PDF'));
        self::assertSame(hash('sha256', $bytes), $signature->getPdfSha256());

        $expectedHash = hash('sha256', json_encode([
            'quoteId' => $quote->getId()->toRfc4122(),
            'package' => 'standard',
            'maxPages' => $quote->getPackage()->getMaxPages(),
            'totalOneShot' => 59900,
            'totalMonthly' => 4900,
            'deposit' => 29950,
            'adminMessage' => 'Bienvenue !',
            'clientName' => 'Élodie Bérubé-Gagnon',
            'clientEmail' => 'elodie@example.com',
            'signerName' => 'Élodie Bérubé-Gagnon',
            'locale' => 'fr',
            'cgvVersion' => $cgv->version,
            'cgvText' => $cgv->plainText(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        self::assertSame($expectedHash, $signature->getContentHash());

        self::assertSame(1, $this->signatureCount($quote));
        self::assertEmailCount(2);
        foreach ([0, 1] as $index) {
            $email = self::getMailerMessage($index);
            self::assertInstanceOf(Email::class, $email);
            // The signed PDF, plus the brand logo embedded inline by the email layout.
            $types = array_map(static fn ($part) => $part->getContentType(), $email->getAttachments());
            self::assertSame(1, count(array_keys($types, 'application/pdf', true)), 'exactly one signed PDF');
            self::assertContains('image/png', $types, 'the brand logo is embedded');
        }
    }

    public function testSecondSignIsRefused(): void
    {
        $quote = $this->acceptedQuote();
        $service = $this->service();
        $this->sign($service, $quote);

        try {
            $this->sign($service, $quote);
            self::fail('A second signature must be refused.');
        } catch (InvalidQuoteTransition) {
        }

        self::assertSame(1, $this->signatureCount($quote));
        self::assertCount(1, glob($this->dir . '/*.pdf') ?: []);
    }

    public function testExpiredLinkIsRefused(): void
    {
        $quote = $this->acceptedQuote('-1 minute');

        try {
            $this->sign($this->service(), $quote);
            self::fail('An expired link must be refused.');
        } catch (PaymentLinkExpired) {
        }

        self::assertSame(QuoteStatus::Accepted, $quote->getStatus());
        self::assertSame(0, $this->signatureCount($quote));
    }

    public function testWrongTokenIsRefused(): void
    {
        $quote = $this->acceptedQuote();

        $this->expectException(InvalidPaymentLink::class);

        $this->sign($this->service(), $quote, 'not-the-token');
    }

    public function testUncheckedBoxIsRefused(): void
    {
        $quote = $this->acceptedQuote();

        try {
            $this->sign($this->service(), $quote, accepted: false);
            self::fail('Signing without accepting the terms must be refused.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(QuoteStatus::Accepted, $quote->getStatus());
        self::assertSame(0, $this->signatureCount($quote));
        self::assertDirectoryDoesNotExist($this->dir);
        self::assertEmailCount(0);
    }

    public function testTooShortNameIsRefused(): void
    {
        $quote = $this->acceptedQuote();

        $this->expectException(\InvalidArgumentException::class);

        $this->sign($this->service(), $quote, name: '  É  ');
    }

    public function testMailFailureKeepsTheSignature(): void
    {
        $quote = $this->acceptedQuote();
        $failing = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new \RuntimeException('smtp down');
            }
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error');

        $signature = $this->sign($this->service(new MailerService($failing, 'noreply@ex.test', 'admin@ex.test', 'https://ex.test'), $logger), $quote);

        self::assertSame(QuoteStatus::Signed, $quote->getStatus());
        self::assertNotNull($signature->getPdfPath());
        self::assertSame(1, $this->signatureCount($quote));
    }

    public function testLocksTheQuoteRowInsideATransaction(): void
    {
        $c = self::getContainer();
        $twig = $c->get('twig');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $f) => $f($em));
        $service = new QuoteSignatureService(
            $c->get(PaymentLinkTokens::class),
            $this->cgv,
            new SignedQuotePdfRenderer($twig),
            $this->archive,
            $c->get(MailerService::class),
            $em,
            new NullLogger(),
        );
        $quote = $this->acceptedQuote();
        $em->expects($this->once())->method('refresh')->with($quote, LockMode::PESSIMISTIC_WRITE);

        $this->expectException(InvalidPaymentLink::class);
        $service->sign($quote, 'wrong', 'Jean Dupont', true, SignaturePng::dataUrl(), '127.0.0.1', self::UA);
    }

    public function testNoEmailWhenTheTransactionFails(): void
    {
        $c = self::getContainer();
        $twig = $c->get('twig');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $f) => $f($em));
        $em->method('flush')->willThrowException(new \RuntimeException('commit failed'));
        $sent = [];
        $mailer = new class($sent) implements MailerInterface {
            public function __construct(public array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent[] = $message;
            }
        };
        $service = new QuoteSignatureService(
            $c->get(PaymentLinkTokens::class),
            $this->cgv,
            new SignedQuotePdfRenderer($twig),
            $this->archive,
            new MailerService($mailer, 'noreply@ex.test', 'admin@ex.test', 'https://ex.test'),
            $em,
            new NullLogger(),
        );
        $quote = $this->acceptedQuote();

        try {
            $this->sign($service, $quote);
            self::fail('Expected the flush failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('commit failed', $e->getMessage());
        }
        self::assertSame([], $sent);
    }
}
