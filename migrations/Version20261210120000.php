<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Starter monthly price 29 $ → 39 $. The Stripe Price id of Starter is cleared: it charges 29 $, and checkout falls back to an inline price_data at the quote amount until app:packages:set-stripe-price points Starter at the new 39 $ Price.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE packages SET monthly_price_cents = 3900, stripe_monthly_price_id = NULL WHERE slug = 'starter' AND monthly_price_cents = 2900");
    }

    public function down(Schema $schema): void
    {
        // The old Price id is not restored: checkout uses price_data until app:packages:set-stripe-price is run again.
        $this->addSql("UPDATE packages SET monthly_price_cents = 2900, stripe_monthly_price_id = NULL WHERE slug = 'starter' AND monthly_price_cents = 3900");
    }
}
