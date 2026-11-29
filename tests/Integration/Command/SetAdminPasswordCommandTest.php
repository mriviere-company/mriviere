<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\AdminUser;
use App\Repository\AdminUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * DAMA rolls back each test: the admin created here never reaches the DB.
 */
final class SetAdminPasswordCommandTest extends KernelTestCase
{
    private const EMAIL = 'admin-password-test@example.com';
    private const OLD = 'ancien-mot-de-passe-123';

    private CommandTester $tester;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->tester = new CommandTester($application->find('app:admin:set-password'));

        $admin = new AdminUser(self::EMAIL);
        $admin->setPassword($this->hasher()->hashPassword($admin, self::OLD));
        $this->em()->persist($admin);
        $this->em()->flush();
    }

    public function testChangesThePasswordOfAnExistingAdmin(): void
    {
        $this->tester->setInputs(['Nouveau-Mot-De-Passe-2026', 'Nouveau-Mot-De-Passe-2026']);

        $status = $this->tester->execute(['email' => self::EMAIL]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertTrue($this->hasher()->isPasswordValid($this->reload(), 'Nouveau-Mot-De-Passe-2026'));
        self::assertFalse($this->hasher()->isPasswordValid($this->reload(), self::OLD));
        self::assertStringNotContainsString('Nouveau-Mot-De-Passe-2026', $this->tester->getDisplay());
    }

    public function testRejectsAConfirmationThatDoesNotMatch(): void
    {
        $this->tester->setInputs(['Nouveau-Mot-De-Passe-2026', 'Autre-Mot-De-Passe-2026']);

        $status = $this->tester->execute(['email' => self::EMAIL]);

        self::assertSame(Command::FAILURE, $status);
        self::assertTrue($this->hasher()->isPasswordValid($this->reload(), self::OLD));
    }

    public function testRejectsAPasswordShorterThan12Characters(): void
    {
        $this->tester->setInputs(['court-1234', 'court-1234']);

        $status = $this->tester->execute(['email' => self::EMAIL]);

        self::assertSame(Command::FAILURE, $status);
        self::assertTrue($this->hasher()->isPasswordValid($this->reload(), self::OLD));
    }

    public function testRejectsTheFormerPublicDefaultPassword(): void
    {
        $this->tester->setInputs(['change-me-in-prod', 'change-me-in-prod']);

        $status = $this->tester->execute(['email' => self::EMAIL]);

        self::assertSame(Command::FAILURE, $status);
        self::assertTrue($this->hasher()->isPasswordValid($this->reload(), self::OLD));
    }

    public function testFailsForAnUnknownEmail(): void
    {
        $this->tester->setInputs(['Nouveau-Mot-De-Passe-2026', 'Nouveau-Mot-De-Passe-2026']);

        $status = $this->tester->execute(['email' => 'personne@example.com']);

        self::assertSame(Command::FAILURE, $status);
    }

    public function testRefusesNonInteractiveMode(): void
    {
        $status = $this->tester->execute(['email' => self::EMAIL], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertTrue($this->hasher()->isPasswordValid($this->reload(), self::OLD));
    }

    private function reload(): AdminUser
    {
        $this->em()->clear();
        $admin = self::getContainer()->get(AdminUserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertNotNull($admin);

        return $admin;
    }

    private function hasher(): UserPasswordHasherInterface
    {
        return self::getContainer()->get(UserPasswordHasherInterface::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
