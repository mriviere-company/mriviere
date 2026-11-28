<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quote lifecycle (accept/sign) columns and quote_signatures table.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE quotes
                ADD payment_token_hash CHAR(64) DEFAULT NULL,
                ADD payment_token_expires_at DATETIME DEFAULT NULL,
                ADD accepted_at DATETIME DEFAULT NULL,
                ADD admin_message LONGTEXT DEFAULT NULL
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE quote_signatures (
                id INT AUTO_INCREMENT NOT NULL,
                quote_id CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)',
                signer_name VARCHAR(128) NOT NULL,
                signature_png_base64 LONGTEXT NOT NULL,
                signer_email VARCHAR(180) NOT NULL,
                ip VARCHAR(45) NOT NULL,
                user_agent VARCHAR(255) NOT NULL,
                cgv_version VARCHAR(32) NOT NULL,
                locale VARCHAR(5) NOT NULL,
                content_hash CHAR(64) NOT NULL,
                pdf_path VARCHAR(255) DEFAULT NULL,
                pdf_sha256 CHAR(64) DEFAULT NULL,
                signed_at DATETIME NOT NULL,
                invalidated_at DATETIME DEFAULT NULL,
                INDEX IDX_quote_signatures_quote (quote_id),
                PRIMARY KEY (id),
                CONSTRAINT FK_quote_signatures_quote FOREIGN KEY (quote_id) REFERENCES quotes (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quote_signatures');
        $this->addSql('ALTER TABLE quotes DROP payment_token_hash, DROP payment_token_expires_at, DROP accepted_at, DROP admin_message');
    }
}
