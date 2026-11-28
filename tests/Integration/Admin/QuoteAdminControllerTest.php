<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin;

use App\Config\PackageSlug;
use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Repository\PackageRepository;
use Symfony\Component\Uid\Uuid;

final class QuoteAdminControllerTest extends AdminWebTestCase
{
    private function makeQuote(QuoteStatus $status = QuoteStatus::Pending): Quote
    {
        $c = static::getContainer();
        $package = $c->get(PackageRepository::class)->findOneBySlug(PackageSlug::Starter);
        $quote = new Quote($package, 'Client Test', 'client@example.com', '0612345678', 'Un projet de test.');
        $quote->setStatus($status);
        // The dev DB still has quotes.id as CHAR(36) (schema drift vs the BINARY(16) mapping), which
        // mangles bytes >= 0x80 and makes a reloaded quote unfindable. Use an ASCII-only binary id.
        $ascii = '';
        for ($i = 0; $i < 16; ++$i) {
            $ascii .= chr(random_int(0x21, 0x7e));
        }
        (new \ReflectionProperty(Quote::class, 'id'))->setValue($quote, Uuid::fromBinary($ascii));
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
}
