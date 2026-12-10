<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Monthly prices: Starter 29 → 59 $, Standard 49 → 79 $, Premium 79 → 99 $. Each changed package loses its Stripe Price id (it charges the old amount): checkout falls back to an inline price_data at the quote amount until app:packages:set-stripe-price points it at its new Price.';
    }

    public function up(Schema $schema): void
    {
        // Premium first: its old price (7900) is Standard's new one, but each line also filters on the slug.
        $this->addSql("UPDATE packages SET monthly_price_cents = 9900, stripe_monthly_price_id = NULL WHERE slug = 'premium' AND monthly_price_cents = 7900");
        $this->addSql("UPDATE packages SET monthly_price_cents = 7900, stripe_monthly_price_id = NULL WHERE slug = 'standard' AND monthly_price_cents = 4900");
        $this->addSql("UPDATE packages SET monthly_price_cents = 5900, stripe_monthly_price_id = NULL WHERE slug = 'starter' AND monthly_price_cents = 2900");
    }

    public function down(Schema $schema): void
    {
        // The old Price ids are not restored: checkout uses price_data until app:packages:set-stripe-price is run again.
        $this->addSql("UPDATE packages SET monthly_price_cents = 2900, stripe_monthly_price_id = NULL WHERE slug = 'starter' AND monthly_price_cents = 5900");
        $this->addSql("UPDATE packages SET monthly_price_cents = 4900, stripe_monthly_price_id = NULL WHERE slug = 'standard' AND monthly_price_cents = 7900");
        $this->addSql("UPDATE packages SET monthly_price_cents = 7900, stripe_monthly_price_id = NULL WHERE slug = 'premium' AND monthly_price_cents = 9900");
    }
}
