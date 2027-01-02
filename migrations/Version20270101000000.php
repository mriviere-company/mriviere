<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101000000 extends AbstractMigration
{
    private const ENGLISH_LABELS = [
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

    private const ENGLISH_BIO = 'Ten years building websites for international media (Marie Claire, TechRadar, Kiplinger), '
        . 'major Québec companies (Vidéotron, TVA Nouvelles, Groupe Investiir, Groupe Alesco) and small businesses in real '
        . 'estate and healthcare. A graduate of École 42 in Paris, now based in Brossard, I bring that same craft, usually '
        . 'reserved for big brands, to tradespeople and local shops that want a website that truly feels like their own.';

    public function getDescription(): string
    {
        return 'English content: profile_content.bio_en and an English label for each package feature; missing word in the French bio.';
    }

    /** MariaDB commits on ALTER TABLE. Every step can run again if a previous attempt stopped halfway. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Nullable: the previous version of the code still works on this schema (rollback).
        $this->addSql('ALTER TABLE profile_content ADD COLUMN IF NOT EXISTS bio_en LONGTEXT DEFAULT NULL');
        $this->addSql('UPDATE profile_content SET bio_en = ? WHERE bio_en IS NULL', [self::ENGLISH_BIO]);
        $this->addSql("UPDATE profile_content SET bio = REPLACE(bio, 'Dix à concevoir', 'Dix ans à concevoir') WHERE bio LIKE 'Dix à concevoir%'");

        $this->rewriteFeatures(static function (array $feature): array {
            $english = self::ENGLISH_LABELS[$feature['label'] ?? ''] ?? null;

            return $english === null ? $feature : $feature + ['labelEn' => $english];
        });
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE profile_content DROP COLUMN IF EXISTS bio_en');
        $this->rewriteFeatures(static function (array $feature): array {
            unset($feature['labelEn']);

            return $feature;
        });
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $rewrite */
    private function rewriteFeatures(\Closure $rewrite): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, features FROM packages') as $row) {
            $features = json_decode((string) $row['features'], true, flags: \JSON_THROW_ON_ERROR);
            $rewritten = array_map($rewrite, $features);
            if ($rewritten !== $features) {
                $this->addSql('UPDATE packages SET features = ? WHERE id = ?', [json_encode($rewritten, \JSON_THROW_ON_ERROR), $row['id']]);
            }
        }
    }
}
