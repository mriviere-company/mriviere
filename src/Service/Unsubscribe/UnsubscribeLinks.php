<?php

declare(strict_types=1);

namespace App\Service\Unsubscribe;

use App\Entity\EmailRecipient;

/**
 * Signed unsubscribe links: no email in the URL, only the recipient id and an HMAC whose
 * key is derived from the application secret (no extra secret on the server; rotating
 * APP_SECRET invalidates the links already sent).
 */
final readonly class UnsubscribeLinks
{
    private string $key;

    public function __construct(string $secret, private string $publicBaseUrl)
    {
        $this->key = hash_hmac('sha256', 'unsubscribe-link', $secret);
    }

    public function sign(string $recipientId): string
    {
        return substr(hash_hmac('sha256', $recipientId, $this->key), 0, 32);
    }

    public function verify(string $recipientId, string $signature): bool
    {
        return hash_equals($this->sign($recipientId), $signature);
    }

    public function url(EmailRecipient $recipient, string $locale): string
    {
        $id = (string) $recipient->getId();

        return sprintf('%s/desabonnement/%s/%s?locale=%s', rtrim($this->publicBaseUrl, '/'), $id, $this->sign($id),
            $locale === 'en' ? 'en' : 'fr');
    }
}
