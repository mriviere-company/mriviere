<?php

declare(strict_types=1);

namespace App\Tests\Integration\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261201000000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

require_once \dirname(__DIR__, 3).'/migrations/Version20261201000000.php';

/**
 * The production migration really rewrites a row that still has the old « .fr ou .com » label, and running it on a
 * row already rewritten (or edited by hand) changes nothing. DAMA rolls every write back.
 */
final class PackageDomainLabelMigrationTest extends KernelTestCase
{
    public function testRewritesTheOldLabelAndIsHarmlessWhenRunAgain(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE packages SET features = REPLACE(features, '(.com ou .ca)', '(.fr ou .com)') WHERE slug = 'starter'");
        self::assertStringContainsString('(.fr ou .com)', (string) $connection->fetchOne("SELECT features FROM packages WHERE slug = 'starter'"));

        $this->runMigration($connection);
        $after = (string) $connection->fetchOne("SELECT features FROM packages WHERE slug = 'starter'");
        self::assertStringContainsString('(.com ou .ca)', $after);
        self::assertStringNotContainsString('.fr', $after);

        $this->runMigration($connection);
        self::assertSame($after, (string) $connection->fetchOne("SELECT features FROM packages WHERE slug = 'starter'"));
    }

    private function runMigration(Connection $connection): void
    {
        $migration = new Version20261201000000($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
