<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Config\PackageSlug;
use App\Config\QuoteOrigin;
use App\Entity\EmailRecipient;
use App\Entity\Quote;
use App\Repository\EmailRecipientRepository;
use App\Repository\PackageRepository;
use App\Service\Unsubscribe\UnsubscribeLinks;
use App\Service\Unsubscribe\UnsubscribeList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UnsubscribeListTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private UnsubscribeList $list;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->list = new UnsubscribeList($this->em, $this->em->getRepository(EmailRecipient::class),
            new UnsubscribeLinks('test-secret', 'https://exemple.test'));
    }

    private function quote(string $email, QuoteOrigin $origin = QuoteOrigin::Web, string $locale = 'fr'): Quote
    {
        $package = self::getContainer()->get(PackageRepository::class)->findOneBySlug(PackageSlug::Starter);
        $quote = new Quote($package, 'Marie Test', $email, '4505550100', 'Un projet de test.');

        return $quote->setOrigin($origin)->setLocale($locale);
    }

    private function unsubscribed(string $email, string $when): EmailRecipient
    {
        $recipient = new EmailRecipient($email);
        $recipient->unsubscribe(new \DateTimeImmutable($when));
        $this->em->persist($recipient);
        $this->em->flush();

        return $recipient;
    }

    public function testLinkForReusesOneRowPerAddressWhateverTheCase(): void
    {
        $first = $this->list->linkFor($this->quote('Marie@Exemple.ca ', locale: 'en'));
        $second = $this->list->linkFor($this->quote('marie@exemple.ca'));

        self::assertSame(strtok($first, '?'), strtok($second, '?'));
        self::assertStringEndsWith('?locale=en', $first);
        self::assertStringEndsWith('?locale=fr', $second);
        $repo = self::getContainer()->get(EmailRecipientRepository::class);
        self::assertSame(1, $repo->count(['email' => 'marie@exemple.ca']));
        self::assertNotNull($repo->findByEmail(' MARIE@exemple.ca'));
    }

    public function testBlockedSinceForPhoneAndOldWebQuotes(): void
    {
        $this->unsubscribed('marie@exemple.ca', '-1 day');
        $this->unsubscribed('paul@exemple.ca', '+1 day'); // quote below created "before" this unsubscription

        self::assertNotNull($this->list->blockedSince($this->quote('Marie@exemple.ca', QuoteOrigin::Phone)));
        self::assertNotNull($this->list->blockedSince($this->quote('paul@exemple.ca')));
        self::assertNull($this->list->blockedSince($this->quote('marie@exemple.ca')), 'web request made after unsubscribing');
        self::assertNull($this->list->blockedSince($this->quote('autre@exemple.ca', QuoteOrigin::Phone)));
        self::assertNotNull($this->list->unsubscribedAt(' MARIE@exemple.ca'));
    }

    public function testUnsubscribeOnlyCountsOnce(): void
    {
        $recipient = new EmailRecipient('marie@exemple.ca');

        self::assertTrue($recipient->unsubscribe(new \DateTimeImmutable('2026-12-01 10:00')));
        self::assertFalse($recipient->unsubscribe(new \DateTimeImmutable('2026-12-02 10:00')));
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00'), $recipient->getUnsubscribedAt());
        self::assertTrue($recipient->isUnsubscribed());
    }

    public function testAWebRequestAfterOptingOutReopensTheLink(): void
    {
        $recipient = $this->unsubscribed('marie@exemple.ca', '-1 day');

        $this->list->linkFor($this->quote('marie@exemple.ca')); // web request made after the opt-out

        self::assertFalse($recipient->isUnsubscribed(), 'the new email must carry a working link');
        self::assertTrue($recipient->unsubscribe(new \DateTimeImmutable()), 'a second opt-out is recorded');
        self::assertNotNull($this->list->blockedSince($this->quote('marie@exemple.ca', QuoteOrigin::Phone)));
    }

    public function testLinkForRefusesABlockedQuote(): void
    {
        $this->unsubscribed('marie@exemple.ca', '-1 day');

        $this->expectException(\LogicException::class);
        $this->list->linkFor($this->quote('marie@exemple.ca', QuoteOrigin::Phone));
    }
}
