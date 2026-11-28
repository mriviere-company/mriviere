<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * quotes.id and quote_signatures.quote_id were CHAR(36) utf8mb4, but Symfony's `uuid` Doctrine type
 * writes 16 raw bytes on MariaDB (no native GUID type). Bytes that are not valid UTF-8 were replaced
 * by `?` on write, so quotes could no longer be reloaded by id. Both columns become BINARY(16).
 *
 * An id is kept when its 16 bytes survived intact; otherwise it is unrecoverable and the quote gets
 * a fresh UUID v7 (timestamp taken from created_at, 74 random bits from RANDOM_BYTES()).
 */
final class Version20261128000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store quote UUIDs as BINARY(16): quotes.id and quote_signatures.quote_id were CHAR(36), '
            . 'which corrupted the raw 16-byte ids written by Doctrine. Quotes whose stored id is corrupted '
            . 'receive a new UUID v7 (the old one cannot be recovered).';
    }

    /** MariaDB commits implicitly on every ALTER TABLE: a wrapping transaction would be a lie. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->supportsRandomBytes(),
            'RANDOM_BYTES() is unavailable: this migration requires MariaDB 10.10+ (or MySQL 8). Nothing was changed.',
        );

        $this->addSql('ALTER TABLE quote_signatures DROP FOREIGN KEY FK_quote_signatures_quote');

        $this->addSql('ALTER TABLE quotes ADD id_bin BINARY(16) DEFAULT NULL FIRST');

        // Intact = 16 single-byte characters and no `?` substitution. Anything else gets a new
        // UUID v7: 48-bit ms timestamp | version 7 + 12 random bits | variant 10 + 62 random bits.
        $this->addSql(<<<'SQL'
            UPDATE quotes SET id_bin = IF(
                LENGTH(id) = 16 AND CHAR_LENGTH(id) = 16 AND LOCATE('?', id) = 0,
                CAST(id AS BINARY(16)),
                UNHEX(CONCAT(
                    LPAD(HEX(FLOOR(UNIX_TIMESTAMP(created_at) * 1000)), 12, '0'),
                    '7',
                    SUBSTRING(HEX(RANDOM_BYTES(2)), 2, 3),
                    LPAD(HEX((ASCII(RANDOM_BYTES(1)) & 63) | 128), 2, '0'),
                    HEX(RANDOM_BYTES(7))
                ))
            )
        SQL);

        $this->addSql('ALTER TABLE quote_signatures ADD quote_id_bin BINARY(16) DEFAULT NULL AFTER quote_id');
        $this->addSql('UPDATE quote_signatures s INNER JOIN quotes q ON q.id = s.quote_id SET s.quote_id_bin = q.id_bin');
        $this->addSql('ALTER TABLE quote_signatures DROP INDEX IDX_quote_signatures_quote, DROP quote_id');
        $this->addSql('ALTER TABLE quote_signatures CHANGE quote_id_bin quote_id BINARY(16) NOT NULL');
        $this->addSql('CREATE INDEX IDX_quote_signatures_quote ON quote_signatures (quote_id)');

        $this->addSql('ALTER TABLE quotes DROP PRIMARY KEY, DROP id');
        $this->addSql('ALTER TABLE quotes CHANGE id_bin id BINARY(16) NOT NULL, ADD PRIMARY KEY (id)');

        $this->addSql('ALTER TABLE quote_signatures ADD CONSTRAINT FK_quote_signatures_quote FOREIGN KEY (quote_id) REFERENCES quotes (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigration('Les identifiants corrompus ne peuvent pas être restaurés.');
    }

    private function supportsRandomBytes(): bool
    {
        try {
            $this->connection->fetchOne('SELECT RANDOM_BYTES(1)');

            return true;
        } catch (DbalException) {
            return false;
        }
    }
}
