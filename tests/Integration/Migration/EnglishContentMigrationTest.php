<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20270101000000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

require_once \dirname(__DIR__, 3).'/migrations/Version20270101000000.php';

/** Starts from the production content of 2027-01-01. DAMA rolls every write back. */
final class EnglishContentMigrationTest extends KernelTestCase
{
    private const LABELS = [
        'Design responsive (mobile / desktop)' => 'Responsive design (mobile / desktop)',
        'Nom de domaine (.com ou .ca)' => 'Domain name (.com or .ca)',
        'Certificat SSL (HTTPS)' => 'SSL certificate (HTTPS)',
        'Formulaire de contact' => 'Contact form',
        'Intégration Google Maps' => 'Google Maps integration',
        'Galerie photos' => 'Photo gallery',
        'Optimisation SEO de base' => 'Basic SEO',
        'Blog / Actualités' => 'Blog / News',
        'Rapport mensuel de visites' => 'Monthly visitor report',
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    /** Only the data statements: the ALTER TABLE would commit the test transaction, and the column already exists. */
    private function runMigration(): void
    {
        $migration = new Version20270101000000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            if (!str_starts_with($query->getStatement(), 'ALTER')) {
                $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }
    }

    /** @param list<array<string, mixed>> $features */
    private function storeFeatures(string $slug, array $features): void
    {
        $this->connection->executeStatement('UPDATE packages SET features = ? WHERE slug = ?', [json_encode($features), $slug]);
    }

    /** @return list<array<string, mixed>> */
    private function features(string $slug): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT features FROM packages WHERE slug = ?', [$slug]), true);
    }

    public function testAddsTheEnglishLabelsAndKeepsEverythingElse(): void
    {
        $before = [];
        foreach (array_keys(self::LABELS) as $i => $label) {
            $before[] = ['label' => $label, 'included' => $i < 5];
        }
        $this->storeFeatures('starter', $before);

        $this->runMigration();

        $after = $this->features('starter');
        self::assertSame(self::LABELS, array_column($after, 'labelEn', 'label'));
        self::assertSame(array_column($before, 'included'), array_column($after, 'included'));
    }

    public function testLeavesUnknownAndAlreadyTranslatedLabelsAlone(): void
    {
        $features = [
            ['label' => 'Boutique en ligne', 'included' => true],
            ['label' => 'Galerie photos', 'labelEn' => 'Picture gallery', 'included' => true],
        ];
        $this->storeFeatures('starter', $features);

        $this->runMigration();

        self::assertEquals($features, $this->features('starter'));
    }

    public function testFillsTheEnglishBioAndFixesTheFrenchTypoOnly(): void
    {
        $this->connection->executeStatement("UPDATE profile_content SET bio = 'Dix à concevoir des sites web pour des médias. Dix à table.', bio_en = NULL");

        $this->runMigration();

        $profile = $this->connection->fetchAssociative('SELECT bio, bio_en FROM profile_content');
        self::assertSame('Dix ans à concevoir des sites web pour des médias. Dix à table.', $profile['bio']);
        self::assertStringStartsWith('Ten years building websites', $profile['bio_en']);
    }

    public function testRunningItAgainChangesNothing(): void
    {
        $this->connection->executeStatement("UPDATE profile_content SET bio = 'Dix ans à concevoir des sites.', bio_en = 'Edited by hand.'");
        $this->runMigration();
        $read = fn () => [$this->connection->fetchAllAssociative('SELECT slug, features FROM packages ORDER BY id'), $this->connection->fetchAllAssociative('SELECT bio, bio_en FROM profile_content')];
        $first = $read();

        $this->runMigration();

        self::assertSame($first, $read());
        self::assertSame([['bio' => 'Dix ans à concevoir des sites.', 'bio_en' => 'Edited by hand.']], $first[1]);
    }
}
