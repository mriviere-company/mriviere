<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Config\PackageSlug;
use App\Repository\PackageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * DAMA wraps each test in a rolled-back transaction: the packages loaded by the
 * fixtures are restored after every test.
 */
final class SetPackageStripePriceCommandTest extends KernelTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->tester = new CommandTester($application->find('app:packages:set-stripe-price'));
    }

    public function testUpdatesThePriceIdOfThePackage(): void
    {
        $before = $this->priceIdOf(PackageSlug::Starter);

        $status = $this->tester->execute(['slug' => 'starter', 'priceId' => 'price_1LiveStarter29']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame('price_1LiveStarter29', $this->priceIdOf(PackageSlug::Starter));
        self::assertStringContainsString('price_1LiveStarter29', $this->tester->getDisplay());
        self::assertStringContainsString($before ?? '(aucun)', $this->tester->getDisplay());
    }

    public function testRejectsAnUnknownSlug(): void
    {
        $status = $this->tester->execute(['slug' => 'gold', 'priceId' => 'price_1Abc']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('starter, standard, premium', $this->tester->getDisplay());
    }

    public function testRejectsAValueThatIsNotAStripePriceId(): void
    {
        $before = $this->priceIdOf(PackageSlug::Standard);

        $status = $this->tester->execute(['slug' => 'standard', 'priceId' => 'prod_1Abc']);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame($before, $this->priceIdOf(PackageSlug::Standard));
    }

    public function testClearOptionRemovesThePriceId(): void
    {
        $status = $this->tester->execute(['slug' => 'premium', '--clear' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertNull($this->priceIdOf(PackageSlug::Premium));
    }

    public function testRequiresAPriceIdOrTheClearOption(): void
    {
        $before = $this->priceIdOf(PackageSlug::Premium);

        $status = $this->tester->execute(['slug' => 'premium']);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame($before, $this->priceIdOf(PackageSlug::Premium));
    }

    private function priceIdOf(PackageSlug $slug): ?string
    {
        $container = self::getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $package = $container->get(PackageRepository::class)->findOneBySlug($slug);
        self::assertNotNull($package, sprintf('Package %s missing from fixtures.', $slug->value));

        return $package->getStripeMonthlyPriceId();
    }
}
