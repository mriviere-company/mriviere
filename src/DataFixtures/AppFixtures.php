<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Config\PackageSlug;
use App\Config\QuoteStatus;
use App\Entity\AdminUser;
use App\Entity\ContactMessage;
use App\Entity\Package;
use App\Entity\ProfileContent;
use App\Entity\Quote;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AppFixtures extends Fixture
{
    public function __construct(private readonly UserPasswordHasherInterface $hasher)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $admin = new AdminUser($_ENV['ADMIN_EMAIL'] ?? 'contact@rivierematthieu.com');
        // No default password in the code (the repository is public): ADMIN_INITIAL_PASSWORD
        // if set (e.g. in .env.local for dev), otherwise a random one nobody knows —
        // then run `php bin/console app:admin:set-password <email>`.
        $initial = trim((string) ($_ENV['ADMIN_INITIAL_PASSWORD'] ?? ''));
        $admin->setPassword($this->hasher->hashPassword($admin, $initial !== '' ? $initial : bin2hex(random_bytes(24))));
        $manager->persist($admin);

        $packages = $this->createPackages();
        $packages[0]->setStripeMonthlyPriceId($_ENV['STRIPE_PRICE_STARTER'] ?? null);
        $packages[1]->setStripeMonthlyPriceId($_ENV['STRIPE_PRICE_STANDARD'] ?? null);
        $packages[2]->setStripeMonthlyPriceId($_ENV['STRIPE_PRICE_PREMIUM'] ?? null);
        foreach ($packages as $package) {
            $manager->persist($package);
        }

        $profile = new ProfileContent();
        $profile->setBio(
            "Dix ans à concevoir des sites web pour des médias internationaux (Marie Claire, " .
            "TechRadar, Kiplinger), de grands acteurs québécois (Vidéotron, TVA Nouvelles, " .
            "Groupe Investiir, Groupe Alesco) et des PME dans l'immobilier et la santé. Diplômé " .
            "de l'École 42 à Paris, aujourd'hui établi à Brossard, je mets ce même savoir-faire " .
            "— celui réservé aux grandes marques — au service des artisans et petits commerces " .
            "qui veulent un site vraiment à leur image."
        );
        $profile->setBioEn(
            'Ten years building websites for international media (Marie Claire, TechRadar, ' .
            'Kiplinger), major Québec companies (Vidéotron, TVA Nouvelles, Groupe Investiir, ' .
            'Groupe Alesco) and small businesses in real estate and healthcare. A graduate of ' .
            'École 42 in Paris, now based in Brossard, I bring that same craft, usually ' .
            'reserved for big brands, to tradespeople and local shops that want a website that ' .
            'truly feels like their own.'
        );
        $profile->setStack(['PHP 8.4', 'Symfony 8', 'Doctrine ORM', 'MariaDB', 'Vue 3', 'TypeScript', 'Vite', 'Pinia', 'SCSS', 'Stripe', 'Hostinger', 'GitHub Actions']);
        $profile->setLinks([
            'github' => 'https://github.com/mriviere-company',
            'linkedin' => 'https://www.linkedin.com/in/rivierematthieu/',
        ]);
        $manager->persist($profile);

        if (($_ENV['APP_ENV'] ?? 'dev') === 'dev') {
            $this->createDevSeeds($manager, $packages);
        }

        $manager->flush();
    }

    /** @return list<Package> */
    private function createPackages(): array
    {
        $starter = new Package(PackageSlug::Starter, 'Starter');
        $starter->setOneShotPriceCents(119900)
            ->setMonthlyPriceCents(5900)
            ->setMaxPages(3)
            ->setSortOrder(1)
            ->setHighlighted(false)
            ->setFeatures([
                ['label' => 'Design responsive (mobile / desktop)', 'labelEn' => 'Responsive design (mobile / desktop)', 'included' => true],
                ['label' => 'Nom de domaine (.com ou .ca)', 'labelEn' => 'Domain name (.com or .ca)', 'included' => true],
                ['label' => 'Certificat SSL (HTTPS)', 'labelEn' => 'SSL certificate (HTTPS)', 'included' => true],
                ['label' => 'Formulaire de contact', 'labelEn' => 'Contact form', 'included' => true],
                ['label' => 'Intégration Google Maps', 'labelEn' => 'Google Maps integration', 'included' => true],
                ['label' => 'Galerie photos', 'labelEn' => 'Photo gallery', 'included' => false],
                ['label' => 'Optimisation SEO de base', 'labelEn' => 'Basic SEO', 'included' => false],
                ['label' => 'Blog / Actualités', 'labelEn' => 'Blog / News', 'included' => false],
                ['label' => 'Rapport mensuel de visites', 'labelEn' => 'Monthly visitor report', 'included' => false],
            ]);

        $standard = new Package(PackageSlug::Standard, 'Standard');
        $standard->setOneShotPriceCents(209900)
            ->setMonthlyPriceCents(7900)
            ->setMaxPages(5)
            ->setSortOrder(2)
            ->setHighlighted(true)
            ->setFeatures([
                ['label' => 'Design responsive (mobile / desktop)', 'labelEn' => 'Responsive design (mobile / desktop)', 'included' => true],
                ['label' => 'Nom de domaine (.com ou .ca)', 'labelEn' => 'Domain name (.com or .ca)', 'included' => true],
                ['label' => 'Certificat SSL (HTTPS)', 'labelEn' => 'SSL certificate (HTTPS)', 'included' => true],
                ['label' => 'Formulaire de contact', 'labelEn' => 'Contact form', 'included' => true],
                ['label' => 'Intégration Google Maps', 'labelEn' => 'Google Maps integration', 'included' => true],
                ['label' => 'Galerie photos', 'labelEn' => 'Photo gallery', 'included' => true],
                ['label' => 'Optimisation SEO de base', 'labelEn' => 'Basic SEO', 'included' => true],
                ['label' => 'Blog / Actualités', 'labelEn' => 'Blog / News', 'included' => false],
                ['label' => 'Rapport mensuel de visites', 'labelEn' => 'Monthly visitor report', 'included' => false],
            ]);

        $premium = new Package(PackageSlug::Premium, 'Premium');
        $premium->setOneShotPriceCents(349900)
            ->setMonthlyPriceCents(9900)
            ->setMaxPages(8)
            ->setSortOrder(3)
            ->setHighlighted(false)
            ->setFeatures([
                ['label' => 'Design responsive (mobile / desktop)', 'labelEn' => 'Responsive design (mobile / desktop)', 'included' => true],
                ['label' => 'Nom de domaine (.com ou .ca)', 'labelEn' => 'Domain name (.com or .ca)', 'included' => true],
                ['label' => 'Certificat SSL (HTTPS)', 'labelEn' => 'SSL certificate (HTTPS)', 'included' => true],
                ['label' => 'Formulaire de contact', 'labelEn' => 'Contact form', 'included' => true],
                ['label' => 'Intégration Google Maps', 'labelEn' => 'Google Maps integration', 'included' => true],
                ['label' => 'Galerie photos', 'labelEn' => 'Photo gallery', 'included' => true],
                ['label' => 'Optimisation SEO de base', 'labelEn' => 'Basic SEO', 'included' => true],
                ['label' => 'Blog / Actualités', 'labelEn' => 'Blog / News', 'included' => true],
                ['label' => 'Rapport mensuel de visites', 'labelEn' => 'Monthly visitor report', 'included' => true],
            ]);

        return [$starter, $standard, $premium];
    }

    /** @param list<Package> $packages */
    private function createDevSeeds(ObjectManager $manager, array $packages): void
    {
        $quote = new Quote(
            package: $packages[1],
            clientName: 'Camille Dupont',
            clientEmail: 'camille.dupont@example.ca',
            clientPhone: '514 123 4567',
            projectDescription: "Clinique d'orthophonie à Montréal. Besoin d'une vitrine avec horaires, présentation des thérapies, formulaire de prise de rendez-vous, intégration Google Maps. Contenu fourni.",
        );
        $quote->setClientCompany('Clinique Dupont');
        $quote->setClientAddress('14 rue Sherbrooke Ouest, Montréal (Québec) H3A 1G1');
        $quote->setStatus(QuoteStatus::Pending);
        $manager->persist($quote);

        $quote2 = new Quote(
            package: $packages[2],
            clientName: 'Lucas Martin',
            clientEmail: 'l.martin@example.ca',
            clientPhone: '418 555 0199',
            projectDescription: "Pâtisserie artisanale à Québec. Nouvelle ouverture. Besoin d'une vitrine, galerie produits, blog actualités, prises de commandes simples par formulaire.",
        );
        $quote2->setClientCompany('Maison Martin');
        $quote2->setStatus(QuoteStatus::DepositPaid);
        $manager->persist($quote2);

        foreach ([
            ['Sophie Bernard', 'sophie.bernard@example.ca', "Bonjour, je tiens un salon de coiffure à Laval et je voudrais un site simple. Pouvez-vous me rappeler ?"],
            ['Hugo Petit', 'hugo@example.com', "Hello, looking for a dev to redo our non-profit website in Québec City. Available?"],
            ['Manon Garnier', 'm.garnier@example.ca', "Devis pour 5 pages avec blog ? Combien de temps ?"],
        ] as [$name, $email, $body]) {
            $manager->persist(new ContactMessage($name, $email, $body));
        }
    }
}
