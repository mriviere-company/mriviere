<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Package names in title case: STARTER → Starter, STANDARD → Standard, PREMIUM → Premium (catalogue only; quotes reference the package by FK, signed PDFs stay as archived).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET name = 'Starter' WHERE name = 'STARTER'");
        $this->addSql("UPDATE packages SET name = 'Standard' WHERE name = 'STANDARD'");
        $this->addSql("UPDATE packages SET name = 'Premium' WHERE name = 'PREMIUM'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET name = 'STARTER' WHERE name = 'Starter'");
        $this->addSql("UPDATE packages SET name = 'STANDARD' WHERE name = 'Standard'");
        $this->addSql("UPDATE packages SET name = 'PREMIUM' WHERE name = 'Premium'");
    }
}
