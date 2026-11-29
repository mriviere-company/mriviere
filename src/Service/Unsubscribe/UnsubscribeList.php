<?php

declare(strict_types=1);

namespace App\Service\Unsubscribe;

use App\Config\QuoteOrigin;
use App\Entity\EmailRecipient;
use App\Entity\Quote;
use App\Repository\EmailRecipientRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Unsubscribe links for quote emails and the rule that blocks them (spec §6.4). */
final readonly class UnsubscribeList
{
    public function __construct(
        private EntityManagerInterface $em,
        private EmailRecipientRepository $recipients,
        private UnsubscribeLinks $links,
    ) {
    }

    /**
     * Finds or creates the address's row, then returns its link in the quote's language.
     * Callers check blockedSince() first; a web request made after an opt-out re-opens the row,
     * so the link in this new email works (CASL) and a new opt-out blocks again.
     */
    public function linkFor(Quote $quote): string
    {
        $recipient = $this->recipients->findByEmail($quote->getClientEmail());
        if ($recipient === null) {
            $recipient = new EmailRecipient($quote->getClientEmail());
            $this->em->persist($recipient);
            $this->em->flush();
        } elseif ($recipient->isUnsubscribed()) {
            if ($this->blockedSince($quote) !== null) {
                throw new \LogicException('No quote email may go to an address that unsubscribed.');
            }
            $recipient->resubscribe();
            $this->em->flush();
        }

        return $this->links->url($recipient, $quote->getLocale());
    }

    /**
     * Unsubscription date when it forbids emailing this quote: the address opted out, unless
     * the person asked again through the public form afterwards (web quote created later).
     */
    public function blockedSince(Quote $quote): ?\DateTimeImmutable
    {
        $since = $this->unsubscribedAt($quote->getClientEmail());
        if ($since === null) {
            return null;
        }
        if ($quote->getOrigin() === QuoteOrigin::Web && $quote->getCreatedAt() > $since) {
            return null;
        }

        return $since;
    }

    public function unsubscribedAt(string $email): ?\DateTimeImmutable
    {
        return $this->recipients->findByEmail($email)?->getUnsubscribedAt();
    }
}
