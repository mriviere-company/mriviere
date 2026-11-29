<?php

declare(strict_types=1);

namespace App\Command;

use App\Config\PackageSlug;
use App\Repository\PackageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets the Stripe monthly Price of a package. The price id lives in the
 * `packages` table (not in .env): switching Stripe from test to live keys
 * requires pointing each package at its live Price with this command.
 * Without a price id, checkout falls back to an inline `price_data`.
 */
#[AsCommand(
    name: 'app:packages:set-stripe-price',
    description: 'Associe un forfait (starter|standard|premium) à son Price Stripe mensuel.',
)]
final class SetPackageStripePriceCommand extends Command
{
    private const PRICE_ID_PATTERN = '/^price_[A-Za-z0-9]+$/';

    public function __construct(
        private readonly PackageRepository $packages,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Forfait : starter, standard ou premium')
            ->addArgument('priceId', InputArgument::OPTIONAL, 'Identifiant du Price Stripe (price_…)')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Retire le Price : le paiement utilisera un price_data');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $slug = PackageSlug::tryFrom((string) $input->getArgument('slug'));
        if ($slug === null) {
            $allowed = implode(', ', array_map(static fn (PackageSlug $s) => $s->value, PackageSlug::cases()));
            $io->error(sprintf('Forfait inconnu. Valeurs possibles : %s.', $allowed));
            return Command::FAILURE;
        }

        $clear = (bool) $input->getOption('clear');
        $priceId = $input->getArgument('priceId');
        $priceId = is_string($priceId) ? trim($priceId) : null;

        if (!$clear && ($priceId === null || $priceId === '')) {
            $io->error('Indiquez un identifiant price_… ou l\'option --clear.');
            return Command::FAILURE;
        }
        if (!$clear && preg_match(self::PRICE_ID_PATTERN, (string) $priceId) !== 1) {
            $io->error('Identifiant invalide : un Price Stripe commence par « price_ ».');
            return Command::FAILURE;
        }

        $package = $this->packages->findOneBySlug($slug);
        if ($package === null) {
            $io->error(sprintf('Forfait %s absent de la base.', $slug->value));
            return Command::FAILURE;
        }

        $before = $package->getStripeMonthlyPriceId();
        $after = $clear ? null : $priceId;
        $package->setStripeMonthlyPriceId($after);
        $this->em->flush();

        $io->success(sprintf('%s : %s → %s', $slug->value, $before ?? '(aucun)', $after ?? '(aucun)'));

        return Command::SUCCESS;
    }
}
