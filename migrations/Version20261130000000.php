<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quote origin: web (public form, all existing quotes) or phone (created from the admin after a call).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE quotes ADD origin VARCHAR(16) DEFAULT 'web' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quotes DROP origin');
    }
}
