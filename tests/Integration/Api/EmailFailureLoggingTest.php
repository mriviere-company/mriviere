<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * A failing email send must not break the request (the data is saved), but it
 * must leave a trace in the logs instead of disappearing silently.
 */
final class EmailFailureLoggingTest extends WebTestCase
{
    private KernelBrowser $client;
    /** @var list<array{string, string}> */
    private array $records = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->records = [];
        $container = static::getContainer();
        $container->set('mailer.mailer', new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('SMTP indisponible (test)');
            }
        });
        $records = &$this->records;
        $container->set('monolog.logger', new class($records) extends AbstractLogger {
            /** @param list<array{string, string}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, $message . ' ' . json_encode($context)];
            }
        });
    }

    public function testQuoteRequestStillSucceedsAndLogsTheEmailFailure(): void
    {
        $this->post('/api/quotes', [
            'package' => 'standard', 'clientName' => 'Jean Test', 'clientEmail' => 'jean@example.ca',
            'clientPhone' => '514 555 0100', 'projectDescription' => 'Un projet de test assez long.', 'locale' => 'fr',
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($this->hasErrorMentioning('SMTP indisponible'), 'the email failure must be logged');
    }

    public function testContactMessageStillSucceedsAndLogsTheEmailFailure(): void
    {
        $this->post('/api/contact', ['name' => 'Jean Test', 'email' => 'jean@example.ca', 'message' => 'Bonjour, un message de test.']);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->hasErrorMentioning('SMTP indisponible'), 'the email failure must be logged');
    }

    /** @param array<string, string> $body */
    private function post(string $uri, array $body): void
    {
        $this->client->request('POST', $uri, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    }

    private function hasErrorMentioning(string $needle): bool
    {
        foreach ($this->records as [$level, $text]) {
            if (in_array($level, ['error', 'critical', 'alert', 'emergency'], true) && str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }
}
