<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Repository\PackageRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The site is Québécois (CLAUDE.md): no package may offer a .fr domain. The fixtures seed the label and the
 * migration Version20261201000000 rewrites it in an existing database (production included).
 */
final class PackageFeaturesTest extends KernelTestCase
{
    public function testEveryPackageOffersDotComOrDotCaAndNeverDotFr(): void
    {
        self::bootKernel();
        $packages = self::getContainer()->get(PackageRepository::class)->findAll();
        self::assertNotEmpty($packages);

        foreach ($packages as $package) {
            $labels = array_column($package->getFeatures(), 'label');
            self::assertContains('Nom de domaine (.com ou .ca)', $labels);
            foreach ($labels as $label) {
                self::assertStringNotContainsString('.fr', $label);
            }
        }
    }
}
