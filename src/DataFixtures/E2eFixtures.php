<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Config\PackageSlug;
use App\Entity\Package;
use App\Entity\Quote;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\OrderedFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\Uid\Uuid;

/**
 * Two accepted quotes with a known payment-link token, for the Playwright suite
 * (`tests/e2e/quote.spec.ts`). Never loaded in prod.
 *
 * Alone, keeping the rest of the database (re-run it before each Playwright run:
 * signing moves the quotes to `signed`):
 *
 *     php bin/console doctrine:fixtures:load --group=e2e --append --no-interaction
 *
 * Idempotent: it deletes its own two quotes (fixed ids) before recreating them.
 * Ordered rather than dependent on AppFixtures: the bundle pulls a fixture's
 * dependencies into `--group`, so `--group=e2e --append` would reload AppFixtures
 * (duplicate admin and packages). Ordered fixtures run after the unordered
 * AppFixtures in a full load.
 */
final class E2eFixtures extends Fixture implements FixtureGroupInterface, OrderedFixtureInterface
{
    public const E2E_QUOTE_FR = '01938a00-0000-7000-8000-00000000e2f1';
    public const E2E_QUOTE_EN = '01938a00-0000-7000-8000-00000000e2e1';
    public const E2E_TOKEN = 'e2e-token-0123456789abcdefghijklmnopqrstuv';

    public static function getGroups(): array
    {
        return ['e2e'];
    }

    public function getOrder(): int
    {
        return 100;
    }

    public function load(ObjectManager $manager): void
    {
        if (($_ENV['APP_ENV'] ?? 'dev') === 'prod') {
            return;
        }

        $quotes = [
            [self::E2E_QUOTE_FR, 'fr', PackageSlug::Standard, 'Élodie Bérubé-Gagnon', 'e2e.fr@example.ca', 'Message de test E2E : maquette sous deux semaines après le paiement.'],
            [self::E2E_QUOTE_EN, 'en', PackageSlug::Starter, 'Jordan Smith', 'e2e.en@example.ca', null],
        ];

        foreach ($quotes as [$id]) {
            $existing = $manager->find(Quote::class, Uuid::fromString($id));
            if ($existing !== null) {
                // quote_signatures rows go with it (ON DELETE CASCADE).
                $manager->remove($existing);
            }
        }
        $manager->flush();

        $now = new \DateTimeImmutable();
        $idProperty = new \ReflectionProperty(Quote::class, 'id');
        foreach ($quotes as [$id, $locale, $slug, $name, $email, $adminMessage]) {
            $package = $this->package($manager, $slug);
            $quote = new Quote(
                package: $package,
                clientName: $name,
                clientEmail: $email,
                clientPhone: '514 555 0100',
                projectDescription: 'Devis de test automatisé (Playwright).',
            );
            $idProperty->setValue($quote, Uuid::fromString($id));
            $quote->setLocale($locale);
            $quote->accept(
                $package,
                $package->getOneShotPriceCents(),
                $package->getMonthlyPriceCents(),
                $adminMessage,
                hash('sha256', self::E2E_TOKEN),
                $now->modify('+30 days'),
                $now,
            );
            $manager->persist($quote);
        }
        $manager->flush();
    }

    private function package(ObjectManager $manager, PackageSlug $slug): Package
    {
        $package = $manager->getRepository(Package::class)->findOneBy(['slug' => $slug]);
        if (!$package instanceof Package) {
            throw new \RuntimeException(sprintf('Package "%s" not found: load AppFixtures first.', $slug->value));
        }

        return $package;
    }
}
