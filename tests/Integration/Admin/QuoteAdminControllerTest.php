<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Repository\PackageRepository;
use App\Service\Pdf\SignedQuoteArchive;

final class QuoteAdminControllerTest extends AdminWebTestCase
{
    private function makeQuote(QuoteStatus $status = QuoteStatus::Pending): Quote
    {
        $c = static::getContainer();
        $package = $c->get(PackageRepository::class)->findOneBySlug(PackageSlug::Starter);
        $quote = new Quote($package, 'Client Test', 'client@example.com', '0612345678', 'Un projet de test.');
        $quote->setStatus($status);
        $em = $c->get('doctrine')->getManager();
        $em->persist($quote);
        $em->flush();

        return $quote;
    }

    /** @param array<string, mixed> $payload */
    private function post(Quote $q, string $action, array $payload): array
    {
        $this->client->request('POST', sprintf('/api/admin/quotes/%s/%s', $q->getId(), $action), [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    public function testAcceptPendingQuote(): void
    {
        $q = $this->makeQuote();
        $body = $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 39900, 'totalMonthly' => 2900]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('accepted', $body['status']);
        self::assertTrue($body['mailSent']);
        self::assertEmailCount(1);
    }

    public function testAcceptWithPackageChangeAndCustomAmounts(): void
    {
        $q = $this->makeQuote();
        $body = $this->post($q, 'accept', ['package' => 'standard', 'totalOneShot' => 69900, 'totalMonthly' => 5500, 'message' => 'Ajusté']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('standard', $body['package']);
        self::assertSame(69900, $body['totalOneShot']);
        self::assertSame(5500, $body['totalMonthly']);
        self::assertSame('Ajusté', $body['adminMessage']);
    }

    public function testAcceptRejectsZeroAmount(): void
    {
        $q = $this->makeQuote();
        $body = $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 0, 'totalMonthly' => 2900]);

        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('totalOneShot', $body['fields']);
    }

    /** Stripe's unit_amount tops out at 99 999 999 cents. */
    public function testAcceptRejectsAmountsAboveTheStripeMaximum(): void
    {
        $q = $this->makeQuote();
        $body = $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 100_000_000, 'totalMonthly' => 100_000_000]);

        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('totalOneShot', $body['fields']);
        self::assertArrayHasKey('totalMonthly', $body['fields']);
    }

    public function testAcceptAllowsTheStripeMaximum(): void
    {
        $q = $this->makeQuote();
        $body = $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 99_999_999, 'totalMonthly' => 99_999_999]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(99_999_999, $body['totalOneShot']);
    }

    public function testAcceptOnPaidQuoteIs409(): void
    {
        $q = $this->makeQuote(QuoteStatus::DepositPaid);
        $body = $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 39900, 'totalMonthly' => 2900]);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('Transition impossible', $body['error']);
    }

    public function testDeclineSendsEmail(): void
    {
        $q = $this->makeQuote();
        $body = $this->post($q, 'decline', ['message' => 'Hors périmètre']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('declined', $body['status']);
        self::assertEmailCount(1);
    }

    public function testShowExposesLinkState(): void
    {
        $q = $this->makeQuote();
        $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 39900, 'totalMonthly' => 2900]);

        $this->client->request('GET', '/api/admin/quotes/' . $q->getId());
        $body = json_decode($this->client->getResponse()->getContent(), true);

        self::assertFalse($body['paymentLinkExpired']);
        self::assertNotNull($body['paymentLinkExpiresAt']);
        self::assertNotNull($body['acceptedAt']);
        self::assertSame([], $body['signatures']);
    }

    /** @var list<string> */
    private array $storedPdfs = [];

    protected function tearDown(): void
    {
        if ($this->storedPdfs !== []) {
            $dir = (string) static::getContainer()->getParameter('app.signed_quotes_dir');
            foreach ($this->storedPdfs as $name) {
                @unlink($dir . '/' . $name);
            }
        }
        parent::tearDown();
    }

    /** @return array{Quote, QuoteSignature} */
    private function signedQuoteWithPdf(string $pdfBytes, bool $storeFile = true): array
    {
        $c = static::getContainer();
        $q = $this->makeQuote(QuoteStatus::Signed);
        $signature = new QuoteSignature($q, 'Client Test', 'AAAA', 'client@example.com', '127.0.0.1', 'PHPUnit', '2026-11-28', 'fr', str_repeat('c', 64), new \DateTimeImmutable());
        if ($storeFile) {
            $name = $c->get(SignedQuoteArchive::class)->store($q, $pdfBytes);
            $this->storedPdfs[] = $name;
        } else {
            $name = $q->getId()->toRfc4122() . '-20261128000000-deadbeef.pdf';
        }
        $signature->attachPdf($name, hash('sha256', $pdfBytes));
        $em = $c->get('doctrine')->getManager();
        $em->persist($signature);
        $em->flush();

        return [$q, $signature];
    }

    public function testSignaturePdfIsDownloadable(): void
    {
        [$q, $signature] = $this->signedQuoteWithPdf('%PDF-1.7 signed quote');

        $this->client->request('GET', sprintf('/api/admin/quotes/%s/signatures/%d/pdf', $q->getId(), $signature->getId()));

        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('%PDF-1.7 signed quote', $response->getContent());
    }

    public function testSignaturePdfOfAnotherQuoteIs404(): void
    {
        [, $signature] = $this->signedQuoteWithPdf('%PDF-1.7 other');
        $other = $this->makeQuote(QuoteStatus::Signed);

        $this->client->request('GET', sprintf('/api/admin/quotes/%s/signatures/%d/pdf', $other->getId(), $signature->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testSignaturePdfWithMissingFileIs404(): void
    {
        [$q, $signature] = $this->signedQuoteWithPdf('%PDF-1.7 gone', storeFile: false);

        $this->client->request('GET', sprintf('/api/admin/quotes/%s/signatures/%d/pdf', $q->getId(), $signature->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testUnknownSignaturePdfIs404(): void
    {
        $q = $this->makeQuote(QuoteStatus::Signed);

        $this->client->request('GET', sprintf('/api/admin/quotes/%s/signatures/999999999/pdf', $q->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testDetailAndListExposeOrigin(): void
    {
        $q = $this->makeQuote();
        $q->setOrigin(QuoteOrigin::Phone);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->client->request('GET', sprintf('/api/admin/quotes/%s', $q->getId()));
        $detail = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('phone', $detail['origin']);

        $this->client->request('GET', '/api/admin/quotes');
        $list = json_decode($this->client->getResponse()->getContent(), true);
        $mine = array_values(array_filter($list['quotes'], static fn (array $i) => $i['id'] === (string) $q->getId()));
        self::assertSame('phone', $mine[0]['origin']);
    }

    public function testRevalidatingAPhoneQuoteResendsTheCallTemplate(): void
    {
        $q = $this->makeQuote(QuoteStatus::Accepted);
        $q->setOrigin(QuoteOrigin::Phone);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->post($q, 'accept', ['package' => 'starter', 'totalOneShot' => 119900, 'totalMonthly' => 2900]);

        self::assertResponseStatusCodeSame(200);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailHtmlBodyContains($email, 'Suite à notre conversation téléphonique');
        self::assertEmailHtmlBodyContains($email, '/desabonnement/');
    }
}
