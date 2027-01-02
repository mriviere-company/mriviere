<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Config\PackageSlug;
use App\Entity\ContactMessage;
use App\Entity\ManagedSite;
use App\Entity\Package;
use App\Entity\Quote;
use App\Entity\SiteDailyStats;
use App\Entity\SiteHealthCheck;
use App\Repository\CallbackRequestRepository;
use App\Repository\ContactMessageRepository;
use App\Repository\ManagedSiteRepository;
use App\Repository\PackageRepository;
use App\Repository\QuoteRepository;
use App\Repository\QuoteSignatureRepository;
use App\Repository\SiteDailyStatsRepository;
use App\Repository\SiteHealthCheckRepository;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Every ordered list of the site, without the string directions deprecated by Doctrine ORM 3.8 (one log line per visit in prod). */
final class OrderingTest extends KernelTestCase
{
    use VerifyDeprecations;

    private EntityManagerInterface $em;

    #[Before]
    public function refuseStringDirections(): void
    {
        $this->expectNoDeprecationWithIdentifier('https://github.com/doctrine/orm/issues/11313');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function repo(string $class): object
    {
        return self::getContainer()->get($class);
    }

    /** @param list<object> $entities */
    private function save(array $entities): void
    {
        array_map($this->em->persist(...), $entities);
        $this->em->flush();
    }

    private static function createdAt(object $entity, string $date): object
    {
        new \ReflectionProperty($entity, 'createdAt')->setValue($entity, new \DateTimeImmutable($date));

        return $entity;
    }

    public function testPackagesFollowTheirSortOrder(): void
    {
        $slugs = array_map(static fn (Package $p) => $p->getSlug(), $this->repo(PackageRepository::class)->findActiveOrdered());

        self::assertSame([PackageSlug::Starter, PackageSlug::Standard, PackageSlug::Premium], $slugs);
    }

    public function testQuotesAndMessagesStartWithTheMostRecent(): void
    {
        $package = $this->repo(PackageRepository::class)->findActiveOrdered()[0];
        $quote = static fn (string $name, string $date) => self::createdAt(new Quote($package, $name, 'a@example.ca', '514 555 0100', 'Projet.'), $date);
        $message = static fn (string $name, string $date) => self::createdAt(new ContactMessage($name, 'a@example.ca', 'Bonjour.'), $date);
        $this->save([$quote('Ancien', '2090-01-01'), $quote('Récent', '2090-01-02'), $message('Ancien', '2090-01-01'), $message('Récent', '2090-01-02')]);

        self::assertSame(['Récent', 'Ancien'], array_map(static fn (Quote $q) => $q->getClientName(), $this->repo(QuoteRepository::class)->findRecent(2)));
        self::assertSame(['Récent', 'Ancien'], array_map(static fn (ContactMessage $m) => $m->getName(), $this->repo(ContactMessageRepository::class)->findRecent(2)));
        $this->repo(CallbackRequestRepository::class)->findRecent(2);
        $this->repo(QuoteSignatureRepository::class)->findCurrentFor($this->repo(QuoteRepository::class)->findRecent(1)[0]);
        $this->repo(QuoteSignatureRepository::class)->findAllFor($this->repo(QuoteRepository::class)->findRecent(1)[0]);
    }

    public function testManagedSitesAreSortedByLabelAndTheirHistoryByDate(): void
    {
        $b = new ManagedSite('b.example.ca', 'B', str_repeat('b', 64));
        $a = new ManagedSite('a.example.ca', 'A', str_repeat('a', 64));
        $days = [new \DateTimeImmutable('-1 day midnight'), new \DateTimeImmutable('-2 days midnight')];
        $this->save([$b, $a, new SiteDailyStats($a, $days[0]), new SiteDailyStats($a, $days[1]), new SiteHealthCheck($a, 'unreachable')]);

        $sites = $this->repo(ManagedSiteRepository::class);
        self::assertSame(['A', 'B'], array_map(static fn (ManagedSite $s) => $s->getLabel(), $sites->findAllOrdered()));
        self::assertSame(['A', 'B'], array_map(static fn (ManagedSite $s) => $s->getLabel(), $sites->findEnabled()));
        $stats = $this->repo(SiteDailyStatsRepository::class);
        $expected = [$days[1]->format('Y-m-d'), $days[0]->format('Y-m-d')];
        self::assertSame($expected, array_map(static fn (SiteDailyStats $s) => $s->getDay()->format('Y-m-d'), $stats->timeseriesForSite($a)));
        self::assertSame($expected, array_map(static fn (SiteDailyStats $s) => $s->getDay()->format('Y-m-d'), $stats->aggregatedTimeseries()));
        self::assertCount(1, $this->repo(SiteHealthCheckRepository::class)->recentForSite($a));
        self::assertSame(1, $this->repo(SiteHealthCheckRepository::class)->consecutiveFailuresFor($a));
    }
}
