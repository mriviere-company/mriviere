<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\Payment\CheckoutSessionStatus;
use App\Service\StripeService;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\ClientInterface;

/**
 * Drives the real stripe-php SDK through a fake HTTP transport: request building,
 * JSON decoding and error mapping (resource_missing → InvalidRequestException) are the SDK's own.
 */
final class StripeServiceTest extends TestCase
{
    /** @var array<string, list<array{int, array<string, mixed>}>> responses queued per "METHOD path" */
    private array $responses = [];
    /** @var list<string> */
    private array $calls = [];
    private StripeService $service;

    protected function setUp(): void
    {
        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface {
            public function __construct(private StripeServiceTest $test)
            {
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
            {
                return $this->test->respond((string) $method, (string) $absUrl);
            }
        });
        $this->service = new StripeService('sk_test_unit');
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
    }

    /** @return array{string, int, array<string, string>} */
    public function respond(string $method, string $absUrl): array
    {
        $key = strtoupper($method) . ' ' . (string) parse_url($absUrl, PHP_URL_PATH);
        $this->calls[] = $key;
        $queued = $this->responses[$key] ?? [];
        if ($queued === []) {
            self::fail(sprintf('Unexpected Stripe call: %s', $key));
        }
        [$code, $body] = array_shift($queued);
        $this->responses[$key] = $queued;

        return [json_encode($body, JSON_THROW_ON_ERROR), $code, ['request-id' => 'req_unit']];
    }

    /** @param array<string, mixed> $body */
    private function queue(string $key, int $code, array $body): void
    {
        $this->responses[$key][] = [$code, $body];
    }

    /** @return array<string, mixed> */
    private static function session(string $status, ?string $url = null): array
    {
        return ['id' => 'cs_test_1', 'object' => 'checkout.session', 'status' => $status, 'url' => $url];
    }

    /** @return array<string, mixed> */
    private static function error(string $message, ?string $code = null): array
    {
        return ['error' => array_filter(['type' => 'invalid_request_error', 'message' => $message, 'code' => $code])];
    }

    public function testOpenSessionReportsItsUrl(): void
    {
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 200, self::session('open', 'https://checkout.stripe.com/c/pay/cs_test_1'));

        $state = $this->service->sessionState('cs_test_1');

        self::assertSame(CheckoutSessionStatus::Open, $state->status);
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $state->url);
    }

    public function testCompleteSessionIsReportedComplete(): void
    {
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 200, self::session('complete'));

        $state = $this->service->sessionState('cs_test_1');

        self::assertSame(CheckoutSessionStatus::Complete, $state->status);
        self::assertNull($state->url);
    }

    public function testExpiredSessionIsGone(): void
    {
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 200, self::session('expired'));

        self::assertSame(CheckoutSessionStatus::Gone, $this->service->sessionState('cs_test_1')->status);
    }

    public function testUnknownSessionIsGone(): void
    {
        // e.g. a cs_test_… id read with live keys.
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 404, self::error('No such checkout.session: cs_test_1', 'resource_missing'));

        self::assertSame(CheckoutSessionStatus::Gone, $this->service->sessionState('cs_test_1')->status);
    }

    public function testOtherRetrieveErrorsAreRethrown(): void
    {
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 400, self::error('Bad request'));

        $this->expectException(InvalidRequestException::class);

        $this->service->sessionState('cs_test_1');
    }

    public function testExpireOpenSession(): void
    {
        $this->queue('POST /v1/checkout/sessions/cs_test_1/expire', 200, self::session('expired'));

        $this->service->expire('cs_test_1');

        self::assertSame(['POST /v1/checkout/sessions/cs_test_1/expire'], $this->calls);
    }

    public function testExpireUnknownSessionIsANoop(): void
    {
        $this->queue('POST /v1/checkout/sessions/cs_test_1/expire', 404, self::error('No such checkout.session: cs_test_1', 'resource_missing'));
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 404, self::error('No such checkout.session: cs_test_1', 'resource_missing'));

        $this->service->expire('cs_test_1');

        self::assertContains('POST /v1/checkout/sessions/cs_test_1/expire', $this->calls);
    }

    public function testExpireFailureOnAClosedSessionIsIgnored(): void
    {
        $this->queue('POST /v1/checkout/sessions/cs_test_1/expire', 400, self::error('Only Checkout Sessions with a status in ["open"] can be expired.'));
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 200, self::session('complete'));

        $this->service->expire('cs_test_1');

        self::assertSame(['POST /v1/checkout/sessions/cs_test_1/expire', 'GET /v1/checkout/sessions/cs_test_1'], $this->calls);
    }

    public function testExpireFailureWhileStillOpenIsRethrown(): void
    {
        $this->queue('POST /v1/checkout/sessions/cs_test_1/expire', 400, self::error('Something went wrong.'));
        $this->queue('GET /v1/checkout/sessions/cs_test_1', 200, self::session('open', 'https://checkout.stripe.com/c/pay/cs_test_1'));

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('Something went wrong.');

        $this->service->expire('cs_test_1');
    }
}
