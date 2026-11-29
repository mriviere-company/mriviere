<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'New build (one-shot) prices: STARTER 1199 $, STANDARD 2099 $, PREMIUM 3499 $ CAD (monthly unchanged). Existing quotes keep the totals copied at creation.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET one_shot_price_cents = 119900 WHERE slug = 'starter'");
        $this->addSql("UPDATE packages SET one_shot_price_cents = 209900 WHERE slug = 'standard'");
        $this->addSql("UPDATE packages SET one_shot_price_cents = 349900 WHERE slug = 'premium'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET one_shot_price_cents = 39900 WHERE slug = 'starter'");
        $this->addSql("UPDATE packages SET one_shot_price_cents = 59900 WHERE slug = 'standard'");
        $this->addSql("UPDATE packages SET one_shot_price_cents = 89900 WHERE slug = 'premium'");
    }
}
