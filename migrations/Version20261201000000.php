<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Package feature: the domain name is .com or .ca, never .fr (Québec site).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET features = REPLACE(features, '(.fr ou .com)', '(.com ou .ca)')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET features = REPLACE(features, '(.com ou .ca)', '(.fr ou .com)')");
    }
}
