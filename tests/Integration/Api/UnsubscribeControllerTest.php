<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\EmailRecipient;
use App\Service\Unsubscribe\UnsubscribeLinks;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class UnsubscribeControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function recipient(): EmailRecipient
    {
        $recipient = new EmailRecipient('marie@exemple.ca');
        $this->em()->persist($recipient);
        $this->em()->flush();

        return $recipient;
    }

    private function path(EmailRecipient $recipient, ?string $signature = null): string
    {
        $id = (string) $recipient->getId();

        return sprintf('/api/unsubscribe/%s/%s', $id, $signature ?? static::getContainer()->get(UnsubscribeLinks::class)->sign($id));
    }

    /** Fresh copy from the database: the client reboots the kernel (new entity manager) between requests. */
    private function reload(EmailRecipient $recipient): EmailRecipient
    {
        $em = $this->em();
        $em->clear();

        return $em->find(EmailRecipient::class, $recipient->getId());
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testGetShowsMaskedAddressWithoutEmailInResponse(): void
    {
        $this->client->request('GET', $this->path($this->recipient()));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['maskedEmail' => 'm•••@exemple.ca', 'unsubscribed' => false], $this->json());
        self::assertStringNotContainsString('marie@exemple.ca', (string) $this->client->getResponse()->getContent());
    }

    public function testGetDoesNotUnsubscribe(): void
    {
        $recipient = $this->recipient();

        $this->client->request('GET', $this->path($recipient));

        self::assertFalse($this->reload($recipient)->isUnsubscribed());
        self::assertEmailCount(0);
    }

    public function testPostUnsubscribesOnceAndAlertsAdminOnce(): void
    {
        $recipient = $this->recipient();
        $path = $this->path($recipient);

        $this->client->request('POST', $path);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['maskedEmail' => 'm•••@exemple.ca', 'unsubscribed' => true], $this->json());
        self::assertEmailCount(1);
        self::assertSame('Désabonnement — marie@exemple.ca', self::getMailerMessage()?->getSubject());
        $first = $this->reload($recipient)->getUnsubscribedAt();
        self::assertNotNull($first);

        $this->client->request('POST', $path);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->json()['unsubscribed']);
        self::assertEmailCount(1); // the test container keeps mailer events across requests: still one in total
        self::assertEquals($first, $this->reload($recipient)->getUnsubscribedAt());
    }

    /** @return iterable<string, array{string}> */
    public static function badLinks(): iterable
    {
        foreach (['GET', 'POST'] as $method) {
            yield "$method tampered" => [$method, 'tampered'];
            yield "$method truncated" => [$method, 'truncated'];
            yield "$method unknown id" => [$method, 'unknown'];
            yield "$method not a uuid" => [$method, 'not-uuid'];
        }
    }

    #[DataProvider('badLinks')]
    public function testInvalidLinksAre404AndWriteNothing(string $method, string $case): void
    {
        $recipient = $this->recipient();
        $id = (string) $recipient->getId();
        $signature = static::getContainer()->get(UnsubscribeLinks::class)->sign($id);
        $path = match ($case) {
            'tampered' => sprintf('/api/unsubscribe/%s/%s', $id, ($signature[0] === 'a' ? 'b' : 'a') . substr($signature, 1)),
            'truncated' => sprintf('/api/unsubscribe/%s/%s', $id, substr($signature, 0, 31)),
            'unknown' => sprintf('/api/unsubscribe/%s/%s', $u = '0192f0c4-7c1e-7d55-9a3b-3c1f2e4d5a6b', static::getContainer()->get(UnsubscribeLinks::class)->sign($u)),
            'not-uuid' => '/api/unsubscribe/pas-un-uuid/' . $signature,
        };

        $this->client->request($method, $path);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'link_invalid'], $this->json());
        self::assertFalse($this->reload($recipient)->isUnsubscribed());
        self::assertEmailCount(0);
    }
}
