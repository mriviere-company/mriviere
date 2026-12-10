<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Profile links: Instagram removed (no longer shown on the site nor returned by /api/profile).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE profile_content SET links = JSON_REMOVE(links, '$.instagram') WHERE JSON_EXISTS(links, '$.instagram')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE profile_content SET links = JSON_SET(links, '$.instagram', 'https://www.instagram.com/matthieu_rvr_/') WHERE NOT JSON_EXISTS(links, '$.instagram')");
    }
}
