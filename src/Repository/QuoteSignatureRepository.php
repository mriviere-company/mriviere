<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Quote;
use App\Entity\QuoteSignature;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QuoteSignature>
 */
class QuoteSignatureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuoteSignature::class);
    }

    public function findCurrentFor(Quote $quote): ?QuoteSignature
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.quote = :q')
            ->andWhere('s.invalidatedAt IS NULL')
            ->setParameter('q', $quote->getId(), 'uuid')
            ->orderBy('s.signedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<QuoteSignature> */
    public function findAllFor(Quote $quote): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.quote = :q')
            ->setParameter('q', $quote->getId(), 'uuid')
            ->orderBy('s.signedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneForQuote(Quote $quote, int $id): ?QuoteSignature
    {
        return $this->findOneBy(['id' => $id, 'quote' => $quote]);
    }
}
