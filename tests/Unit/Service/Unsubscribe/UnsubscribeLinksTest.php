<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Unsubscribe;

use App\Entity\EmailRecipient;
use App\Service\Unsubscribe\UnsubscribeLinks;
use PHPUnit\Framework\TestCase;

final class UnsubscribeLinksTest extends TestCase
{
    private const ID = '0192f0c4-7c1e-7d55-9a3b-3c1f2e4d5a6b';

    public function testSignatureIsStableAnd32Hex(): void
    {
        $links = new UnsubscribeLinks('secret-1', 'https://exemple.test');

        $signature = $links->sign(self::ID);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $signature);
        self::assertSame($signature, $links->sign(self::ID));
        self::assertTrue($links->verify(self::ID, $signature));
    }

    public function testVerifyRejectsTamperedOrTruncated(): void
    {
        $links = new UnsubscribeLinks('secret-1', 'https://exemple.test');
        $signature = $links->sign(self::ID);
        $tampered = ($signature[0] === 'a' ? 'b' : 'a') . substr($signature, 1);

        self::assertFalse($links->verify(self::ID, $tampered));
        self::assertFalse($links->verify(self::ID, substr($signature, 0, 31)));
        self::assertFalse($links->verify(self::ID, ''));
        self::assertFalse($links->verify('0192f0c4-7c1e-7d55-9a3b-3c1f2e4d5a6c', $signature));
    }

    public function testDifferentSecretGivesDifferentSignature(): void
    {
        self::assertNotSame(
            (new UnsubscribeLinks('secret-1', 'https://exemple.test'))->sign(self::ID),
            (new UnsubscribeLinks('secret-2', 'https://exemple.test'))->sign(self::ID),
        );
    }

    public function testUrlHasNoEmailAndCarriesLocale(): void
    {
        $links = new UnsubscribeLinks('secret-1', 'https://exemple.test/');
        $recipient = new EmailRecipient('marie@exemple.ca');
        $id = (string) $recipient->getId();

        $url = $links->url($recipient, 'en');

        self::assertSame(sprintf('https://exemple.test/desabonnement/%s/%s?locale=en', $id, $links->sign($id)), $url);
        self::assertStringNotContainsString('@', $url);
    }
}
