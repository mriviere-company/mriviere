<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AdminUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Sets an admin's password from a hidden, confirmed prompt. Interactive only,
 * so the password never appears in shell history, argv or logs.
 */
#[AsCommand(
    name: 'app:admin:set-password',
    description: 'Change le mot de passe d\'un compte admin (saisie masquée, confirmée).',
)]
final class SetAdminPasswordCommand extends Command
{
    private const MIN_LENGTH = 12;
    /** Former default written in the public repository's fixtures. */
    private const FORBIDDEN = ['change-me-in-prod'];

    public function __construct(
        private readonly AdminUserRepository $admins,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Courriel du compte admin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->isInteractive()) {
            $io->error('Commande interactive uniquement : le mot de passe se saisit au clavier, masqué.');
            return Command::FAILURE;
        }

        $email = trim((string) $input->getArgument('email'));
        $admin = $this->admins->findOneBy(['email' => $email]);
        if ($admin === null) {
            $io->error(sprintf('Aucun compte admin pour « %s ».', $email));
            return Command::FAILURE;
        }

        $password = (string) $io->askHidden(sprintf('Nouveau mot de passe (%d caractères minimum)', self::MIN_LENGTH));
        $confirmation = (string) $io->askHidden('Confirmez le mot de passe');

        if ($password !== $confirmation) {
            $io->error('Les deux saisies ne correspondent pas. Mot de passe inchangé.');
            return Command::FAILURE;
        }
        if (mb_strlen($password) < self::MIN_LENGTH) {
            $io->error(sprintf('Mot de passe trop court (%d caractères minimum). Mot de passe inchangé.', self::MIN_LENGTH));
            return Command::FAILURE;
        }
        if (in_array($password, self::FORBIDDEN, true)) {
            $io->error('Ce mot de passe est public (ancienne valeur par défaut). Choisissez-en un autre.');
            return Command::FAILURE;
        }

        $admin->setPassword($this->hasher->hashPassword($admin, $password));
        $this->em->flush();

        $io->success(sprintf('Mot de passe de %s mis à jour.', $email));

        return Command::SUCCESS;
    }
}
