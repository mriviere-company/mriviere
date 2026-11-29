<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Repository\QuoteRepository;
use App\Repository\QuoteSignatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Deletes a test quote. Without an id it lists the quotes. Guards: a quote
 * linked to Stripe needs --allow-stripe, a signed quote needs --allow-signed.
 * Signed PDFs are never deleted (the archive is write-once): their file names
 * are listed so they can be removed by hand when they were tests.
 */
#[AsCommand(
    name: 'app:quotes:delete',
    description: 'Supprime un devis de test (sans argument : liste les devis).',
)]
final class DeleteQuoteCommand extends Command
{
    private const MIN_PREFIX_LENGTH = 8;
    private const LOOKUP_LIMIT = 1000;

    public function __construct(
        private readonly QuoteRepository $quotes,
        private readonly QuoteSignatureRepository $signatures,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::OPTIONAL, 'Identifiant du devis (complet, ou début unique d\'au moins 8 caractères)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ne pas demander de confirmation')
            ->addOption('allow-stripe', null, InputOption::VALUE_NONE, 'Autoriser la suppression d\'un devis lié à Stripe (client ou abonnement)')
            ->addOption('allow-signed', null, InputOption::VALUE_NONE, 'Autoriser la suppression d\'un devis signé (les PDF restent dans l\'archive)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = trim((string) $input->getArgument('id'));

        if ($id === '') {
            $this->listQuotes($io);
            return Command::SUCCESS;
        }

        $quote = $this->resolve($id, $io);
        if ($quote === null) {
            return Command::FAILURE;
        }

        $signatures = $this->signatures->findAllFor($quote);
        $this->describe($io, $quote, count($signatures));

        if (($quote->getStripeCustomerId() !== null || $quote->getStripeSubscriptionId() !== null) && !$input->getOption('allow-stripe')) {
            $io->error('Ce devis est lié à Stripe (client ou abonnement). Annulez l\'abonnement et remboursez dans Stripe si nécessaire, puis relancez avec --allow-stripe.');
            return Command::FAILURE;
        }
        if ($signatures !== [] && !$input->getOption('allow-signed')) {
            $io->error('Ce devis est signé. Relancez avec --allow-signed pour le supprimer (les PDF signés restent dans l\'archive).');
            return Command::FAILURE;
        }

        if (!$input->getOption('force')) {
            if (!$input->isInteractive()) {
                $io->error('Mode non interactif : ajoutez --force pour confirmer la suppression.');
                return Command::FAILURE;
            }
            if (!$io->confirm('Supprimer définitivement ce devis ?', false)) {
                $io->warning('Suppression annulée.');
                return Command::FAILURE;
            }
        }

        $pdfs = array_values(array_filter(array_map(static fn (QuoteSignature $s) => $s->getPdfPath(), $signatures)));
        foreach ($signatures as $signature) {
            $this->em->remove($signature);
        }
        $this->em->remove($quote);
        $this->em->flush();

        $io->success(sprintf('Devis %s supprimé.', $quote->getId()));
        if ($pdfs !== []) {
            $io->note(array_merge(
                ['PDF signés laissés dans l\'archive (dossier SIGNED_QUOTES_DIR) — à supprimer à la main si c\'était un test :'],
                $pdfs,
            ));
        }

        return Command::SUCCESS;
    }

    private function resolve(string $id, SymfonyStyle $io): ?Quote
    {
        if (Uuid::isValid($id)) {
            $quote = $this->quotes->findById(Uuid::fromString($id));
            if ($quote === null) {
                $io->error('Aucun devis avec cet identifiant.');
            }
            return $quote;
        }

        $prefix = strtolower($id);
        if (strlen($prefix) < self::MIN_PREFIX_LENGTH || preg_match('/^[0-9a-f-]+$/', $prefix) !== 1) {
            $io->error(sprintf('Identifiant invalide : donnez l\'identifiant complet ou un début d\'au moins %d caractères.', self::MIN_PREFIX_LENGTH));
            return null;
        }

        $matches = array_values(array_filter(
            $this->quotes->findRecent(self::LOOKUP_LIMIT),
            static fn (Quote $q) => str_starts_with((string) $q->getId(), $prefix),
        ));
        if ($matches === []) {
            $io->error('Aucun devis ne commence par cet identifiant.');
            return null;
        }
        if (count($matches) > 1) {
            $io->error(array_merge(
                ['Plusieurs devis commencent par cet identifiant, précisez :'],
                array_map(static fn (Quote $q) => sprintf('%s  %s', $q->getId(), $q->getClientName()), $matches),
            ));
            return null;
        }

        return $matches[0];
    }

    private function listQuotes(SymfonyStyle $io): void
    {
        $rows = array_map(static fn (Quote $q) => [
            (string) $q->getId(),
            $q->getClientName(),
            $q->getStatus()->value,
            $q->getCreatedAt()->format('Y-m-d H:i'),
        ], $this->quotes->findRecent(self::LOOKUP_LIMIT));

        if ($rows === []) {
            $io->note('Aucun devis.');
            return;
        }
        $io->table(['Identifiant', 'Client', 'Statut', 'Créé le'], $rows);
        $io->text('Pour supprimer : app:quotes:delete <identifiant>');
    }

    private function describe(SymfonyStyle $io, Quote $quote, int $signatureCount): void
    {
        $io->definitionList(
            ['Identifiant' => (string) $quote->getId()],
            ['Client' => sprintf('%s <%s>', $quote->getClientName(), $quote->getClientEmail())],
            ['Forfait' => $quote->getPackage()->getName()],
            ['Statut' => $quote->getStatus()->value],
            ['Montants' => sprintf('%s $ + %s $/mois', number_format($quote->getTotalOneShotCents() / 100, 2, ',', ' '), number_format($quote->getTotalMonthlyCents() / 100, 2, ',', ' '))],
            ['Créé le' => $quote->getCreatedAt()->format('Y-m-d H:i')],
            ['Stripe' => ($quote->getStripeCustomerId() ?? $quote->getStripeSubscriptionId()) !== null ? 'lié (client/abonnement)' : 'non lié'],
            ['Signatures' => (string) $signatureCount],
        );
    }
}
