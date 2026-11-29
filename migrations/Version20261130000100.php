<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Email recipients: target of the signed unsubscribe link and permanent CASL opt-out (one row per address).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE email_recipients (
                id BINARY(16) NOT NULL,
                email VARCHAR(180) NOT NULL,
                created_at DATETIME NOT NULL,
                unsubscribed_at DATETIME DEFAULT NULL,
                UNIQUE INDEX uniq_email_recipients_email (email),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE email_recipients');
    }
}
